"""Customer-to-customer transfers (was Modules/Transfers). PIN-approved, idempotent."""
from django.db import transaction

from . import aml, ledger
from .identity import verify_pin
from .models import JournalEntry, LedgerAccount, User
from .shared.clock import iso
from .shared.errors import DomainError
from .shared.http import endpoint, header, inputs, western
from .shared.responses import created, ok
from .shared.validation import validate
from .wallets import (assert_can_receive, assert_can_send, assert_minimum, fee_for, mask_name, remaining,
                      resolve_recipient)


def _sender_wallet(sender):
    wallet = sender.wallet
    if wallet is None:
        raise DomainError("wallet_not_found", "لا توجد محفظة لهذا الحساب بعد.", 404)
    return wallet


def _assert_not_self(a, b):
    if a.id == b.id:
        raise DomainError("self_transfer", "لا يمكنك التحويل إلى محفظتك نفسها.", 422)


def preview(sender, to, amount):
    assert_minimum(amount)
    wallet = _sender_wallet(sender)
    recipient = resolve_recipient(to)
    _assert_not_self(wallet, recipient)
    fee = fee_for("transfer", amount)
    return {
        "recipient": {"name": mask_name(recipient.owner.name), "wallet": "•••• " + recipient.number[-4:]},
        "amount_minor": amount,
        "fee_minor": fee,
        "total_minor": amount + fee,
        "balance_after_minor": wallet.balance_minor - amount - fee,
        "remaining": remaining(sender, wallet),
    }


def send(sender, to, amount, note, pin, idempotency_key):
    key = f"transfer:u{sender.id}:{idempotency_key}"
    assert_minimum(amount)
    wallet = _sender_wallet(sender)
    recipient = resolve_recipient(to)

    # A retry of a transfer that already went through: same answer, no second PIN check.
    done = JournalEntry.objects.filter(idempotency_key=key).first()
    if done is not None:
        ledger._load(done)
        same = any(l.account_id == recipient.id and l.amount_minor == amount and l.direction == "credit" for l in done.lines_list())
        if not same:
            raise DomainError("idempotency_conflict", "استُخدم مفتاح العملية نفسه لعملية مختلفة.", 409)
        return done

    _assert_not_self(wallet, recipient)
    verify_pin(sender, pin)
    fee = fee_for("transfer", amount)

    with transaction.atomic():
        locked = {a.id: a for a in LedgerAccount.objects.select_for_update().filter(id__in=[wallet.id, recipient.id]).order_by("id")}
        frm, dst = locked[wallet.id], locked[recipient.id]
        frm.owner = sender
        dst.owner = recipient.owner
        if frm.balance_minor < amount + fee:
            raise DomainError("insufficient_funds", "الرصيد غير كافٍ.", 422)
        assert_can_send(User.objects.get(pk=sender.id), frm, amount + fee)
        assert_can_receive(dst, amount)

        postings = [ledger.debit(frm, amount + fee), ledger.credit(dst, amount)]
        if fee > 0:
            postings.append(ledger.credit(ledger.system("SYS-FEES"), fee))
        entry = ledger.post("transfer", "تحويل", postings, key, sender, {
            "fee_minor": fee,
            "note": note[:140] if note else None,
            "counterparty": {
                "from": {"name": mask_name(sender.name), "wallet": frm.number},
                "to": {"name": mask_name(dst.owner.name), "wallet": dst.number},
            },
        })
        aml.check(sender, frm, entry, amount, "out")
        aml.check(dst.owner, dst, entry, amount, "in")
        return entry


def receipt(entry, wallet_id):
    lines = entry.lines_list()
    mine = next((l for l in lines if l.account_id == wallet_id), None)
    other = next((l for l in lines if l.account_id != wallet_id and l.direction == "credit" and l.account.type != "system"), None)
    meta = entry.metadata or {}
    return {
        "reference": entry.reference,
        "type": entry.type,
        "amount_minor": other.amount_minor if other else None,
        "fee_minor": int(meta.get("fee_minor") or 0),
        "total_minor": mine.amount_minor if mine else None,
        "to": (meta.get("counterparty") or {}).get("to"),
        "note": meta.get("note"),
        "balance_after_minor": mine.balance_after_minor if mine else None,
        "posted_at": iso(entry.posted_at),
    }


def _validated(request, with_pin):
    western(request, "amount_minor", "pin")
    rules = {
        "to": "required|string|max:30",
        "amount_minor": "required|integer|min:1|max:100000000000",
        "note": "nullable|string|max:140",
    }
    if with_pin:
        rules["pin"] = "required|string|digits:6"
    return validate(inputs(request), rules, {"pin.digits": "الرقم السري من 6 أرقام."})


@endpoint("POST", verified=True, throttle="money")
def preview_view(request):
    data = _validated(request, False)
    return ok(preview(request.user, data["to"], int(data["amount_minor"])))


@endpoint("POST", verified=True, throttle="money", idempotent=True)
def store_view(request):
    data = _validated(request, True)
    entry = send(request.user, data["to"], int(data["amount_minor"]), data.get("note"), data["pin"],
                 header(request._request, "Idempotency-Key"))
    return created(receipt(entry, request.user.wallet.id))
