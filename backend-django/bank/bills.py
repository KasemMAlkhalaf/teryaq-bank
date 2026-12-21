"""Paying bills (was Modules/Bills).

1. Inquiry: the biller says what the account owes. Nothing moves.
2. Payment (PIN + Idempotency-Key): amount + fee move from the wallet into
   SYS-BILLERS-PAYABLE, committed BEFORE the biller is called.
3. The biller is told. Paid: done. Refused: the entry is reversed at once. No answer: the
   payment stays "processing" and `bills_reconcile` asks again later.
"""
import hashlib
import re
import secrets
import string
import zlib
from dataclasses import dataclass
from datetime import timedelta

from django.core.cache import cache
from django.db import transaction

from . import aml, ledger
from .conf import cfg
from .identity import verify_pin
from .models import BillPayment, JournalEntry, LedgerAccount, User
from .shared import phone
from .shared.clock import iso, now
from .shared.errors import DomainError
from .shared.http import endpoint, header, inputs
from .shared.responses import Page, created, ok, paginated
from .shared.validation import validate
from .wallets import assert_can_send, assert_minimum, fee_for


@dataclass(frozen=True)
class Bill:
    biller: str
    account: str
    amount_minor: int
    customer_name: str | None
    period: str | None
    due_date: str | None


class BillerError(Exception):
    """The biller answered, and the answer was no."""

    def __init__(self, code, message):
        super().__init__(message)
        self.code = code
        self.message = message


class BillerUnavailable(Exception):
    """No answer from the biller: the outcome is unknown."""


class FakeBillerGateway:
    """Development driver, deterministic by the account's last digit:
    0 no bill due, 1 unknown account, 9 biller refuses, 8 no answer (settled later as paid)."""

    @staticmethod
    def _receipt(ref):
        return "DEMO-" + hashlib.sha1(ref.encode()).hexdigest()[:10].upper()

    def inquire(self, biller, account):
        last = account[-1:]
        if last == "1":
            raise BillerError("bill_not_found", "لا يوجد اشتراك بهذا الرقم لدى الجهة.")
        if last == "0":
            raise BillerError("no_bill_due", "لا توجد فاتورة مستحقة على هذا الاشتراك.")
        pounds = 10_000 + (zlib.crc32((biller + account).encode()) % 90) * 1_000
        t = now()
        prev = t.replace(day=1) - timedelta(days=1)
        return Bill(biller, account, pounds * 100, "مشترك تجريبي", prev.strftime("%Y-%m"),
                    (t + timedelta(days=10)).strftime("%Y-%m-%d"))

    def pay(self, biller, account, amount_minor, our_reference):
        last = account[-1:]
        if last == "9":
            raise BillerError("biller_refused", "رفضت الجهة الدفعة (تجريبي).")
        if last == "8":
            cache.set(f"fake-biller:{our_reference}", "paid", 3600)
            raise BillerUnavailable("The demo biller did not answer.")
        return self._receipt(our_reference)

    def status(self, biller, our_reference):
        if cache.get(f"fake-biller:{our_reference}") == "paid":
            return {"status": "paid", "receipt": self._receipt(our_reference)}
        return {"status": "unknown"}


_gateway = None


def gateway():
    global _gateway
    if _gateway is None:
        driver = cfg("biller_driver")
        if driver != "fake":
            raise ValueError(f"Unknown BILLER_DRIVER [{driver}].")
        _gateway = FakeBillerGateway()
    return _gateway


def billers():
    return [{"code": code, "name": b["name_ar"], "category": b["category"], "account_label": b["account_label"],
             "partial": bool(b["partial"])} for code, b in cfg("billers").items()]


def _normalise(biller, account):
    conf = cfg("billers").get(biller)
    if conf is None:
        raise DomainError("biller_unknown", "هذه الجهة غير متاحة.", 404)
    account = re.sub(r"[\s\-]", "", phone.western_digits(account.strip()))
    if not re.search(conf["pattern"], account):
        raise DomainError("account_invalid", f"{conf['account_label']} غير صحيح.", 422)
    return account


def inquire(biller, account):
    account = _normalise(biller, account)
    try:
        return gateway().inquire(biller, account)
    except BillerError as e:
        raise DomainError(e.code, e.message, 422)
    except BillerUnavailable:
        raise DomainError("biller_unavailable", "الجهة لا تستجيب حالياً. حاول بعد قليل.", 503)


def pay(user, biller, account, amount, pin, idempotency_key):
    done = BillPayment.objects.filter(user_id=user.id, idempotency_key=idempotency_key).first()
    if done is not None:
        if done.biller != biller or done.amount_minor != amount:
            raise DomainError("idempotency_conflict", "استُخدم مفتاح العملية نفسه لعملية مختلفة.", 409)
        return done
    account = _normalise(biller, account)
    # Ask again at payment time: the amount the customer saw must still be right.
    bill = inquire(biller, account)
    if not cfg(f"billers.{biller}.partial") and amount != bill.amount_minor:
        raise DomainError("amount_mismatch", "المبلغ المستحق تغيّر. استعلم عن الفاتورة من جديد.", 409,
                          {"due_minor": bill.amount_minor})
    assert_minimum(amount)
    wallet = user.wallet
    if wallet is None:
        raise DomainError("wallet_not_found", "لا توجد محفظة لهذا الحساب بعد.", 404)
    verify_pin(user, pin)
    fee = fee_for("bill", amount)
    reference = "BP" + "".join(secrets.choice(string.ascii_letters + string.digits) for _ in range(10)).upper()

    with transaction.atomic():
        frm = LedgerAccount.objects.select_for_update().get(pk=wallet.id)
        if frm.balance_minor < amount + fee:
            raise DomainError("insufficient_funds", "الرصيد غير كافٍ.", 422)
        assert_can_send(User.objects.get(pk=user.id), frm, amount + fee)
        name = cfg(f"billers.{biller}.name_ar")
        postings = [ledger.debit(frm, amount + fee), ledger.credit(ledger.system("SYS-BILLERS-PAYABLE"), amount)]
        if fee > 0:
            postings.append(ledger.credit(ledger.system("SYS-FEES"), fee))
        entry = ledger.post("payment", f"دفع فاتورة: {name}", postings, f"bill:u{user.id}:{idempotency_key}", user, {
            "bill": reference, "biller": biller, "account": account, "fee_minor": fee,
            "counterparty": {"to": {"name": name, "wallet": account}},
        })
        payment = BillPayment.objects.create(
            reference=reference, user_id=user.id, wallet_id=frm.id, biller=biller, account=account,
            customer_name=bill.customer_name, amount_minor=amount, fee_minor=fee, status="processing",
            idempotency_key=idempotency_key, entry_id=entry.id,
        )
        aml.check(user, frm, entry, amount, "out")
    return notify_biller(payment)


def notify_biller(payment):
    """Outside any transaction: the money is already safely held."""
    try:
        receipt = gateway().pay(payment.biller, payment.account, payment.amount_minor, payment.reference)
        payment.status, payment.biller_reference, payment.completed_at = "paid", receipt, now()
        payment.save()
    except BillerError as e:
        _refund(payment, e.message)
    except BillerUnavailable:
        pass  # Unknown outcome: never refund on a guess. bills_reconcile decides.
    return BillPayment.objects.get(pk=payment.pk)


def reconcile(older_than_minutes=2):
    done = {"paid": 0, "refunded": 0, "unknown": 0}
    qs = BillPayment.objects.filter(status="processing", created_at__lt=now() - timedelta(minutes=older_than_minutes))
    for p in qs.order_by("id"):
        answer = gateway().status(p.biller, p.reference)
        if answer["status"] == "paid":
            p.status, p.biller_reference, p.completed_at = "paid", answer.get("receipt"), now()
            p.save()
            done["paid"] += 1
        elif answer["status"] == "failed":
            _refund(p, "لم تؤكد الجهة استلام الدفعة.")
            done["refunded"] += 1
        else:
            done["unknown"] += 1
    return done


def _refund(payment, reason):
    with transaction.atomic():
        row = BillPayment.objects.select_for_update().get(pk=payment.id)
        if row.status != "processing":
            return
        reversal = ledger.reverse(JournalEntry.objects.get(pk=row.entry_id), f"لم تتم دفعة الفاتورة: {reason}",
                                  idempotency_key=f"bill-refund:{row.id}")
        row.status, row.failure_reason, row.refund_entry_id, row.completed_at = "refunded", reason[:255], reversal.id, now()
        row.save()


def bill_api(p):
    return {
        "id": p.id,
        "reference": p.reference,
        "biller": p.biller,
        "biller_name": cfg(f"billers.{p.biller}.name_ar", p.biller),
        "account": p.account,
        "customer_name": p.customer_name,
        "amount_minor": p.amount_minor,
        "fee_minor": p.fee_minor,
        "status": p.status,
        "status_label": BillPayment.STATUS_LABELS[p.status],
        "biller_reference": p.biller_reference,
        "failure_reason": p.failure_reason,
        "created_at": iso(p.created_at),
        "completed_at": iso(p.completed_at),
    }


# ---------------------------------------------------------------- views

MONEY = dict(verified=True, throttle="money")


@endpoint("GET", **MONEY)
def billers_view(request):
    return ok(billers())


@endpoint("POST", **MONEY)
def inquiry_view(request):
    data = validate(inputs(request), {"biller": "required|in:" + ",".join(cfg("billers")), "account": "required|string|max:40"})
    bill = inquire(data["biller"], data["account"])
    return ok({
        "biller": bill.biller,
        "biller_name": cfg(f"billers.{bill.biller}.name_ar"),
        "account": bill.account,
        "customer_name": bill.customer_name,
        "amount_minor": bill.amount_minor,
        "period": bill.period,
        "due_date": bill.due_date,
        "partial": bool(cfg(f"billers.{bill.biller}.partial")),
    })


@endpoint("POST", idempotent=True, **MONEY)
def pay_view(request):
    data = inputs(request)
    data["pin"] = phone.western_digits(str(data.get("pin") or "").strip()) or None
    data = validate(data, {
        "biller": "required|in:" + ",".join(cfg("billers")),
        "account": "required|string|max:40",
        "amount_minor": "required|integer|min:1|max:100000000000",
        "pin": "required|string|digits:6",
    }, {"pin.digits": "الرقم السري من 6 أرقام."})
    payment = pay(request.user, data["biller"], data["account"], int(data["amount_minor"]), data["pin"],
                  header(request._request, "Idempotency-Key"))
    return created({**bill_api(payment), "balance_after_minor": request.user.wallet.balance_minor})


@endpoint("GET", **MONEY)
def payments_view(request):
    rows = BillPayment.objects.filter(user_id=request.user.id).order_by("-id")[:30]
    return ok([bill_api(p) for p in rows])


@endpoint("GET", permission="ledger.view")
def admin_view(request):
    status = validate(inputs(request), {"status": "nullable|in:processing,paid,refunded"}).get("status") or "processing"
    qs = BillPayment.objects.filter(status=status).select_related("user").order_by("-id")
    return paginated(Page(qs, request, 25),
                     lambda p: {**bill_api(p), "user": {"id": p.user.id, "name": p.user.name, "phone": p.user.phone}})
