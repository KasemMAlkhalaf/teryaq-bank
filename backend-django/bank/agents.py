"""The agent network: cash in and cash out at shops (was Modules/Agents)."""
import logging
import secrets
from datetime import timedelta

from django.db import transaction

from . import aml, ledger
from .conf import cfg
from .identity import verify_pin
from .ledger import present_account, present_line
from .models import ACCOUNT_STATUS_LABELS, CashOutRequest, JournalEntry, LedgerAccount, User
from .shared import audit, crypto, phone
from .shared.clock import iso, now
from .shared.errors import DomainError, NotFound
from .shared.http import endpoint, get_or_404, header, inputs, int_id, western
from .shared.responses import Page, created, ok, paginated
from .shared.validation import validate
from .wallets import assert_can_receive, assert_can_send, assert_minimum, fee_for, mask_name, resolve_recipient

log = logging.getLogger("bank")
CONFLICT = ("idempotency_conflict", "استُخدم مفتاح العملية نفسه لعملية مختلفة.", 409)
CODE_INVALID = ("code_invalid", "رقم الهاتف أو رمز السحب أو المبلغ غير صحيح.", 422)


# ---------------------------------------------------------------- agents

def register(user, business_name, actor):
    if not user.is_active() or user.phone_verified_at is None:
        raise DomainError("user_not_eligible", "يجب أن يكون الحساب فعّالاً ومؤكَّد الرقم.", 422)
    if LedgerAccount.objects.filter(owner_id=user.id, type="agent_wallet").exists():
        raise DomainError("already_agent", "هذا المستخدم وكيل مسبقاً.", 409)
    with transaction.atomic():
        user.assign_role("agent")
        account = LedgerAccount.objects.create(
            number=ledger.next_wallet_number(), type="agent_wallet", name_ar=business_name, owner_id=user.id,
            currency=cfg("currency"), normal_side="credit", status="active", allow_negative=False, balance_minor=0,
        )
        audit.record("agent.registered", account, {"user_id": user.id, "business": business_name}, actor)
        return account


def float_of(agent):
    account = agent.agent_wallet
    if account is None:
        raise DomainError("not_agent", "هذا الحساب ليس وكيلاً.", 403)
    return account


def cash_in(agent, to, amount, pin, idempotency_key):
    assert_minimum(amount)
    fl = float_of(agent)
    customer = resolve_recipient(to)
    key = f"cashin:a{agent.id}:{idempotency_key}"
    done = JournalEntry.objects.filter(idempotency_key=key).first()
    if done is not None:
        ledger._load(done)
        if not any(l.account_id == customer.id and l.amount_minor == amount for l in done.lines_list()):
            raise DomainError(*CONFLICT)
        return done
    if customer.owner_id == agent.id:
        raise DomainError("self_cash_in", "لا يمكن للوكيل الإيداع في محفظته الشخصية من رصيده.", 422)
    verify_pin(agent, pin)
    fee = fee_for("cash_in", amount)

    with transaction.atomic():
        locked = {a.id: a for a in LedgerAccount.objects.select_for_update().filter(id__in=[fl.id, customer.id]).order_by("id")}
        frm, dst = locked[fl.id], locked[customer.id]
        dst.owner = customer.owner
        if frm.status != "active":
            raise DomainError("account_frozen", "رصيد الوكيل مجمّد.", 409)
        if frm.balance_minor < amount:
            raise DomainError("insufficient_float", "رصيد الوكيل لا يكفي لهذا الإيداع.", 422)
        assert_can_receive(dst, amount - fee)
        postings = [ledger.debit(frm, amount), ledger.credit(dst, amount - fee)]
        if fee > 0:
            postings.append(ledger.credit(ledger.system("SYS-FEES"), fee))
        entry = ledger.post("deposit", "إيداع نقدي لدى وكيل", postings, key, agent, {
            "channel": "agent",
            "fee_minor": fee,
            "counterparty": {
                "from": {"name": frm.name_ar, "wallet": frm.number},
                "to": {"name": mask_name(dst.owner.name), "wallet": dst.number},
            },
        })
        aml.check(dst.owner, dst, entry, amount, "in")
        return entry


# ---------------------------------------------------------------- cash-out

def request_cash_out(user, amount, pin, idempotency_key):
    existing = CashOutRequest.objects.filter(user_id=user.id, idempotency_key=idempotency_key).first()
    if existing is not None:
        if existing.amount_minor != amount:
            raise DomainError(*CONFLICT)
        return existing
    assert_minimum(amount)
    wallet = user.wallet
    if wallet is None:
        raise DomainError("wallet_not_found", "لا توجد محفظة لهذا الحساب بعد.", 404)
    verify_pin(user, pin)
    fee = fee_for("cash_out", amount)

    with transaction.atomic():
        frm = LedgerAccount.objects.select_for_update().get(pk=wallet.id)
        assert_can_send(User.objects.get(pk=user.id), frm, amount + fee)
        if frm.balance_minor < amount + fee:
            raise DomainError("insufficient_funds", "الرصيد غير كافٍ للمبلغ مع رسوم السحب.", 422, {"fee_minor": fee})
        hold = ledger.post("withdrawal", "سحب نقدي لدى وكيل",
                           [ledger.debit(frm, amount + fee), ledger.credit(ledger.system("SYS-CASHOUT-HOLD"), amount + fee)],
                           f"cashout-hold:u{user.id}:{idempotency_key}", user,
                           {"channel": "agent", "fee_minor": fee, "stage": "hold"})
        row = CashOutRequest.objects.create(
            user_id=user.id, wallet_id=frm.id, amount_minor=amount, fee_minor=fee,
            code=f"{secrets.randbelow(1_000_000):06d}", attempts=0, status="pending",
            idempotency_key=idempotency_key, hold_entry_id=hold.id,
            expires_at=now() + timedelta(minutes=int(cfg("cash_out.code_ttl_minutes"))),
        )
        aml.check(user, frm, hold, amount, "out")
        return row


def cancel_cash_out(user, row):
    if row.user_id != user.id:
        raise DomainError("not_found", "العنصر المطلوب غير موجود.", 404)
    return _release(row, "cancelled", "ألغاه العميل")


def expire_overdue():
    count = 0
    for r in CashOutRequest.objects.filter(status="pending", expires_at__lte=now()).order_by("id"):
        try:
            _release(r, "expired", "انتهت صلاحية رمز السحب")
            count += 1
        except DomainError as e:
            # E.g. the wallet was frozen meanwhile: leave it for staff, keep releasing the others.
            log.warning("cash-out %s not released: %s", r.id, e.code)
    return count


def complete_cash_out(agent, fl, phone_number, code, amount, pin, idempotency_key):
    key = f"cashout-settle:a{agent.id}:{idempotency_key}"
    done = CashOutRequest.objects.filter(settle_entry__idempotency_key=key).first()
    if done is not None:
        return done
    customer = User.objects.filter(phone=phone.normalize(phone_number) or "").first()
    if customer is None:
        raise DomainError(*CODE_INVALID)
    verify_pin(agent, pin)
    code = phone.western_digits(code.strip())

    with transaction.atomic():
        open_rows = list(CashOutRequest.objects.select_for_update()
                         .filter(user_id=customer.id, status="pending", expires_at__gt=now()).order_by("id"))
        match = next((r for r in open_rows if crypto.equals(r.code, code) and r.amount_minor == amount), None)
        if match is None:
            # Count the miss on every open withdrawal of this customer; too many cancels them.
            for r in open_rows:
                r.attempts += 1
                r.save(update_fields=["attempts"])
                if r.attempts >= int(cfg("cash_out.max_code_attempts")):
                    _release(r, "cancelled", "محاولات خاطئة كثيرة لرمز السحب")
            result = None
        else:
            total = match.amount_minor + match.fee_minor
            postings = [ledger.debit(ledger.system("SYS-CASHOUT-HOLD"), total), ledger.credit(fl, match.amount_minor)]
            if match.fee_minor > 0:
                postings.append(ledger.credit(ledger.system("SYS-FEES"), match.fee_minor))
            settle = ledger.post("withdrawal", "تسليم سحب نقدي لدى وكيل", postings, key, agent, {
                "channel": "agent", "stage": "settle", "cash_out_id": match.id, "fee_minor": match.fee_minor,
            })
            match.status, match.settle_entry_id, match.agent_account_id, match.closed_at = "completed", settle.id, fl.id, now()
            match.save()
            result = match
    if result is None:
        # Raised after commit so the attempt counts stick.
        raise DomainError(*CODE_INVALID)
    return result


def _release(row, status, reason):
    with transaction.atomic():
        r = CashOutRequest.objects.select_for_update().get(pk=row.id)
        if r.status != "pending":
            raise DomainError("cash_out_closed", "طلب السحب لم يعد قائماً.", 409)
        ledger.reverse(JournalEntry.objects.get(pk=r.hold_entry_id), reason, idempotency_key=f"cashout-release:{r.id}")
        r.status, r.closed_at = status, now()
        r.save()
        return r


def present_withdrawal(r):
    is_open = r.status == "pending" and r.expires_at > now()
    return {
        "id": r.id,
        "amount_minor": r.amount_minor,
        "fee_minor": r.fee_minor,
        "total_minor": r.amount_minor + r.fee_minor,
        "status": r.status,
        "status_label": CashOutRequest.STATUS_LABELS[r.status],
        # Only the owner ever gets this, and only while it can be used.
        "code": r.code if is_open else None,
        "expires_at": iso(r.expires_at),
        "created_at": iso(r.created_at),
        "closed_at": iso(r.closed_at),
    }


# ---------------------------------------------------------------- views: customer

MONEY = dict(verified=True, throttle="money")


@endpoint("GET", "POST", idempotent=("POST",), **MONEY)
def withdrawals_view(request):
    if request.method == "GET":
        rows = CashOutRequest.objects.filter(user_id=request.user.id).order_by("-id")[:20]
        return ok([present_withdrawal(r) for r in rows])
    data = inputs(request)
    data["pin"] = phone.western_digits(str(data.get("pin") or "").strip()) or None
    data = validate(data, {"amount_minor": "required|integer|min:1|max:100000000000", "pin": "required|string|digits:6"})
    row = request_cash_out(request.user, int(data["amount_minor"]), data["pin"], header(request._request, "Idempotency-Key"))
    return created(present_withdrawal(row))


@endpoint("POST", **MONEY)
def quote_view(request):
    amount = int(validate(inputs(request), {"amount_minor": "required|integer|min:1"})["amount_minor"])
    fee = fee_for("cash_out", amount)
    return ok({"amount_minor": amount, "fee_minor": fee, "total_minor": amount + fee})


@endpoint("POST", **MONEY)
def cancel_view(request, withdrawal):
    row = get_or_404(CashOutRequest, pk=int_id(withdrawal))
    return ok(present_withdrawal(cancel_cash_out(request.user, row)))


# ---------------------------------------------------------------- views: agent

AGENT = dict(permission="agent.portal", throttle="money")
AGENT_MESSAGES = {"pin.digits": "الرقم السري من 6 أرقام.", "code.digits": "رمز السحب من 6 أرقام."}


@endpoint("GET", **AGENT)
def agent_view(request):
    fl = float_of(request.user)
    return ok({
        "number": fl.number,
        "number_display": fl.formatted_number(),
        "business_name": fl.name_ar,
        "balance_minor": fl.balance_minor,
        "status": fl.status,
        "status_label": ACCOUNT_STATUS_LABELS[fl.status],
    })


@endpoint("GET", **AGENT)
def agent_transactions_view(request):
    fl = float_of(request.user)
    return paginated(Page(fl.lines.select_related("entry", "account").order_by("-id"), request, 20), present_line)


@endpoint("POST", idempotent=True, **AGENT)
def cash_in_view(request):
    western(request, "amount_minor", "pin", "code")
    data = validate(inputs(request), {
        "to": "required|string|max:30",
        "amount_minor": "required|integer|min:1|max:100000000000",
        "pin": "required|string|digits:6",
    }, AGENT_MESSAGES)
    entry = cash_in(request.user, data["to"], int(data["amount_minor"]), data["pin"], header(request._request, "Idempotency-Key"))
    fl_line = next(l for l in entry.lines_list() if l.direction == "debit")
    meta = entry.metadata or {}
    return created({
        "reference": entry.reference,
        "amount_minor": int(fl_line.amount_minor),
        "fee_minor": int(meta.get("fee_minor") or 0),
        "customer": (meta.get("counterparty") or {}).get("to"),
        "float_balance_after_minor": fl_line.balance_after_minor,
        "posted_at": iso(entry.posted_at),
    })


@endpoint("POST", idempotent=True, **AGENT)
def cash_out_view(request):
    western(request, "amount_minor", "pin", "code")
    data = validate(inputs(request), {
        "phone": "required|string|max:30",
        "code": "required|string|digits:6",
        "amount_minor": "required|integer|min:1",
        "pin": "required|string|digits:6",
    }, AGENT_MESSAGES)
    fl = float_of(request.user)
    done = complete_cash_out(request.user, fl, data["phone"], data["code"], int(data["amount_minor"]), data["pin"],
                             header(request._request, "Idempotency-Key"))
    return ok({
        "message": "سلّم العميل المبلغ نقداً.",
        "pay_cash_minor": done.amount_minor,
        "reference": JournalEntry.objects.get(pk=done.settle_entry_id).reference,
        "float_balance_after_minor": LedgerAccount.objects.get(pk=fl.id).balance_minor,
    })


# ---------------------------------------------------------------- views: staff

def _admin_index(request):
    qs = LedgerAccount.objects.filter(type="agent_wallet").select_related("owner").order_by("id")
    return paginated(Page(qs, request, 50), present_account)


def _admin_store(request):
    def exists(value, data):
        return None if User.objects.filter(pk=int(value)).exists() else "The selected user id is invalid."
    data = validate(inputs(request), {
        "user_id": ["required", "integer", exists],
        "business_name": "required|string|min:3|max:150",
    })
    account = register(User.objects.get(pk=int(data["user_id"])), data["business_name"], request.user)
    account = LedgerAccount.objects.select_related("owner").get(pk=account.pk)
    return created(present_account(account))


@endpoint("GET", "POST", permission="agents.manage")
def admin_agents_view(request):
    return _admin_index(request) if request.method == "GET" else _admin_store(request)
