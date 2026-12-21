"""Merchants: lifecycle, API keys, payments, refunds, mandates, payouts (was Modules/Merchants)."""
import re
import secrets
import string
from datetime import datetime, timedelta

from django.db import connection, transaction
from django.db.models import Case, IntegerField, Q, Sum, Value, When

from . import aml, ledger, webhooks
from .conf import cfg
from .identity import verify_pin
from .models import (JournalEntry, LedgerAccount, Merchant, MerchantApiKey, PaymentIntent, PaymentMandate,
                     PaymentRefund, User)
from .shared import audit, crypto, phone
from .shared.auth import bearer
from .shared.clock import iso, local, now
from .shared.errors import DomainError, NotFound, ValidationFailed
from .shared.http import endpoint, get_or_404, header, inputs, int_id
from .shared.responses import Page, created, ok, paginated
from .shared.validation import validate
from .wallets import assert_can_receive, assert_can_send, assert_minimum, mask_name

CODE_ALPHABET = "23456789ABCDEFGHJKLMNPQRSTUVWXYZ"
ALNUM = string.ascii_letters + string.digits
INACTIVE = ("merchant_inactive", "حساب التاجر غير فعّال.", 403)


def _random(n, alphabet=ALNUM):
    return "".join(secrets.choice(alphabet) for _ in range(n))


def new_id(prefix="pi_"):
    return prefix + _random(24).lower()


def assert_active(merchant):
    if not merchant.is_active():
        raise DomainError(*INACTIVE)


# ---------------------------------------------------------------- merchant service

def apply(owner, name, category):
    if int(owner.kyc_level) < int(cfg("merchants.min_kyc_level")):
        raise DomainError("kyc_level_2_required", "وثّق هويتك (المستوى 2) قبل فتح حساب تاجر.", 403)
    if Merchant.objects.filter(owner_id=owner.id).exists():
        raise DomainError("merchant_exists", "لديك حساب تاجر مسبقاً.", 409)
    with transaction.atomic():
        m = Merchant.objects.create(owner_id=owner.id, name=name, category=category, code=_new_code(),
                                    status="pending", fee_bp=int(cfg("merchants.default_fee_bp")))
        audit.record("merchant.applied", m, {"name": name}, owner)
        return m


def approve(actor, merchant, fee_bp):
    if merchant.status != "pending":
        raise DomainError("merchant_not_pending", "هذا الطلب ليس قيد المراجعة.", 409)
    with transaction.atomic():
        wallet = LedgerAccount.objects.create(
            number=ledger.next_wallet_number(), type="merchant_wallet", name_ar=merchant.name, owner_id=merchant.owner_id,
            currency=cfg("currency"), normal_side="credit", status="active", allow_negative=False, balance_minor=0,
        )
        merchant.status, merchant.wallet_id = "active", wallet.id
        merchant.fee_bp = fee_bp if fee_bp is not None else merchant.fee_bp
        merchant.reviewed_by_id, merchant.reviewed_at, merchant.status_reason = actor.id, now(), None
        merchant.save()
        audit.record("merchant.approved", merchant, {"fee_bp": merchant.fee_bp, "wallet": wallet.number}, actor)
        return merchant


def set_status(actor, merchant, action, reason):
    frm, to = {"reject": ("pending", "rejected"), "suspend": ("active", "suspended"), "reinstate": ("suspended", "active")}[action]
    if merchant.status != frm:
        raise DomainError("merchant_status", "لا يمكن تنفيذ هذا الإجراء على حالة التاجر الحالية.", 409)
    merchant.status, merchant.status_reason, merchant.reviewed_by_id, merchant.reviewed_at = to, reason, actor.id, now()
    merchant.save()
    audit.record(f"merchant.{action}", merchant, {"reason": reason}, actor)
    return merchant


def create_key(owner, merchant, name, webhook_url):
    assert_active(merchant)
    if webhook_url is not None:
        https = webhook_url.startswith("https://")
        if not https and not (cfg("webhooks.allow_http") and webhook_url.startswith("http://")):
            raise ValidationFailed.one("webhook_url", "عنوان الإشعارات يجب أن يبدأ بـ https://")
    if MerchantApiKey.objects.filter(merchant_id=merchant.id, revoked_at__isnull=True).count() >= 5:
        raise DomainError("too_many_keys", "لديك 5 مفاتيح فعّالة؛ ألغِ أحدها أولاً.", 409)
    secret = _random(40)
    webhook_secret = "whsec_" + _random(32)
    key = MerchantApiKey.objects.create(
        merchant_id=merchant.id, name=name, key_id="tbk_" + _random(16).lower(),
        secret_hash=MerchantApiKey.hash_secret(secret), webhook_url=webhook_url, webhook_secret=webhook_secret,
        created_by_id=owner.id,
    )
    audit.record("merchant.key_created", merchant, {"key_id": key.key_id}, owner)
    return key, f"{key.key_id}.{secret}", webhook_secret


def revoke_key(owner, key):
    if key.revoked_at is None:
        key.revoked_at = now()
        key.save()
        audit.record("merchant.key_revoked", key.merchant, {"key_id": key.key_id}, owner)
    return key


def payout(owner, merchant, amount, pin, idempotency_key):
    assert_active(merchant)
    assert_minimum(amount)
    key = f"payout:u{owner.id}:{idempotency_key}"
    done = JournalEntry.objects.filter(idempotency_key=key).first()
    if done is not None:
        return ledger._load(done)
    personal = owner.wallet
    if personal is None:
        raise DomainError("wallet_not_found", "لا توجد محفظة شخصية لصاحب الحساب.", 404)
    verify_pin(owner, pin)
    with transaction.atomic():
        locked = {a.id: a for a in LedgerAccount.objects.select_for_update().filter(id__in=[merchant.wallet_id, personal.id]).order_by("id")}
        frm, to = locked[merchant.wallet_id], locked[personal.id]
        to.owner = owner
        if frm.balance_minor < amount:
            raise DomainError("insufficient_funds", "رصيد التاجر غير كافٍ.", 422)
        assert_can_receive(to, amount)
        entry = ledger.post("transfer", "تحويل من رصيد التاجر إلى المحفظة الشخصية",
                            [ledger.debit(frm, amount), ledger.credit(to, amount)], key, owner, {
                                "payout": True, "merchant_id": merchant.id, "fee_minor": 0,
                                "counterparty": {"from": {"name": merchant.name, "wallet": frm.number},
                                                 "to": {"name": owner.name, "wallet": to.number}},
                            })
        audit.record("merchant.payout", merchant, {"amount_minor": amount, "entry": entry.reference}, owner)
        return entry


def settlement(merchant, date):
    """One day's money for the merchant, in Damascus time."""
    from zoneinfo import ZoneInfo
    from .shared.clock import app_tz
    tz = cfg("timezone")
    start = datetime.strptime(date, "%Y-%m-%d").replace(tzinfo=ZoneInfo(tz)).astimezone(app_tz()).replace(tzinfo=None)
    end = start + timedelta(days=1)
    with connection.cursor() as c:
        c.execute("""SELECT count(*), COALESCE(sum(amount_minor), 0), COALESCE(sum(fee_minor), 0)
                     FROM payment_intents WHERE merchant_id = %s AND status = %s AND paid_at >= %s AND paid_at < %s""",
                  [merchant.id, "succeeded", start, end])
        pn, gross, fees = c.fetchone()
        c.execute("""SELECT count(*), COALESCE(sum(r.amount_minor), 0), COALESCE(sum(r.fee_returned_minor), 0)
                     FROM payment_refunds r JOIN payment_intents i ON i.id = r.intent_id
                     WHERE i.merchant_id = %s AND r.created_at >= %s AND r.created_at < %s""", [merchant.id, start, end])
        rn, ramount, rfees = c.fetchone()
        c.execute("""SELECT COALESCE(sum(l.amount_minor), 0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
                     WHERE l.account_id = %s AND l.direction = 'debit' AND (e.metadata->>'payout')::boolean IS TRUE
                     AND e.posted_at >= %s AND e.posted_at < %s""", [merchant.wallet_id, start, end])
        payouts = int(c.fetchone()[0])
    wallet = LedgerAccount.objects.filter(pk=merchant.wallet_id).first() if merchant.wallet_id else None
    return {
        "date": date,
        "timezone": tz,
        "payments": {"count": int(pn), "gross_minor": int(gross), "fees_minor": int(fees)},
        "refunds": {"count": int(rn), "amount_minor": int(ramount), "fees_returned_minor": int(rfees)},
        "net_minor": int(gross) - int(fees) - (int(ramount) - int(rfees)),
        "payouts_minor": payouts,
        "balance_minor": int(wallet.balance_minor) if wallet else 0,
    }


def _new_code():
    while True:
        code = _random(8, CODE_ALPHABET)
        if not Merchant.objects.filter(code=code).exists():
            return code


# ---------------------------------------------------------------- payments

def create_payment(merchant, key, data, idempotency_key, source="api"):
    assert_active(merchant)
    amount = int(data["amount_minor"])
    existing = PaymentIntent.objects.filter(merchant_id=merchant.id, idempotency_key=idempotency_key).first()
    if existing is not None:
        if existing.amount_minor != amount or existing.merchant_reference != data.get("reference"):
            raise DomainError("idempotency_conflict", "استُخدم مفتاح العملية نفسه لطلب مختلف.", 409)
        return existing
    assert_minimum(amount)
    ttl = min(int(data.get("expires_in_minutes") or cfg("payments.default_ttl_minutes")), int(cfg("payments.max_ttl_minutes")))
    return PaymentIntent.objects.create(
        id=new_id(), merchant_id=merchant.id, api_key_id=key.id if key else None, source=source, amount_minor=amount,
        currency=cfg("currency"), status="requires_payment", merchant_reference=data.get("reference"),
        description=data.get("description"), idempotency_key=idempotency_key, metadata=data.get("metadata"),
        expires_at=now() + timedelta(minutes=max(1, ttl)),
    )


def cancel_payment(intent):
    with transaction.atomic():
        row = PaymentIntent.objects.select_for_update().get(pk=intent.id)
        if row.status != "requires_payment":
            raise DomainError("payment_not_cancellable", "لا يمكن إلغاء طلب دفع مدفوع أو مغلق.", 409)
        row.status, row.closed_at = "cancelled", now()
        row.save()
        webhooks.emit(row.merchant, row.api_key_id, "payment.cancelled", payment_api(row))
        return row


def pay(payer, intent, pin, idempotency_key):
    key = f"payment:u{payer.id}:{idempotency_key}"
    if intent.status == "succeeded" and intent.payer_id == payer.id and intent.entry_id and intent.entry.idempotency_key == key:
        return intent  # a retry of this very payment
    _assert_payable(intent, payer)
    verify_pin(payer, pin)
    with transaction.atomic():
        return _settle(payer, intent.id, key)


def pay_merchant(payer, merchant, amount, note, pin, idempotency_key):
    scoped = f"u{payer.id}:{idempotency_key}"
    existing = PaymentIntent.objects.filter(merchant_id=merchant.id, idempotency_key=scoped).first()
    if existing is not None:
        if existing.amount_minor != amount:
            raise DomainError("idempotency_conflict", "استُخدم مفتاح العملية نفسه لعملية مختلفة.", 409)
        if existing.status == "succeeded":
            return existing
    assert_active(merchant)
    assert_minimum(amount)
    verify_pin(payer, pin)
    with transaction.atomic():
        intent = existing or PaymentIntent(
            id=new_id(), merchant_id=merchant.id, source="qr_static", amount_minor=amount, currency=cfg("currency"),
            status="requires_payment", description=note[:140] if note else None, idempotency_key=scoped,
            expires_at=now() + timedelta(minutes=5),
        )
        intent.save()
        intent.merchant = merchant
        _assert_payable(intent, payer)
        return _settle(payer, intent.id, f"payment:u{payer.id}:{scoped}")


def charge_mandate(mandate, key, amount, reference, description, idempotency_key):
    """Called by charge() inside its transaction, with the mandate locked and its rules checked."""
    intent = PaymentIntent.objects.create(
        id=new_id(), merchant_id=mandate.merchant_id, mandate_id=mandate.id,
        api_key_id=key.id if key else mandate.api_key_id, source="mandate", amount_minor=amount,
        currency=mandate.currency, status="requires_payment", merchant_reference=reference, description=description,
        idempotency_key=idempotency_key, expires_at=now() + timedelta(minutes=5),
    )
    return _settle(User.objects.get(pk=mandate.payer_id), intent.id, f"payment:{intent.id}")


def refund(intent, amount, reason, idempotency_key):
    done = PaymentRefund.objects.filter(intent_id=intent.id, idempotency_key=idempotency_key).first()
    if done is not None:
        if done.amount_minor != amount:
            raise DomainError("idempotency_conflict", "استُخدم مفتاح العملية نفسه لاسترداد مختلف.", 409)
        return done
    if amount <= 0:
        raise DomainError("amount_invalid", "مبلغ الاسترداد غير صحيح.", 422)
    with transaction.atomic():
        row = PaymentIntent.objects.select_for_update().get(pk=intent.id)
        if row.status != "succeeded":
            raise DomainError("payment_not_refundable", "لا يمكن استرداد طلب غير مدفوع.", 409)
        left = row.amount_minor - row.refunded_minor
        if amount > left:
            raise DomainError("refund_too_large", "المبلغ أكبر من المتبقي القابل للاسترداد.", 422, {"refundable_minor": left})
        # The fee comes back in proportion; the last refund takes the remainder.
        fee_back = int(PaymentRefund.objects.filter(intent_id=row.id).aggregate(s=Sum("fee_returned_minor"))["s"] or 0)
        fee_share = row.fee_minor - fee_back if amount == left else row.fee_minor * amount // row.amount_minor
        merchant = Merchant.objects.get(pk=row.merchant_id)
        payer = User.objects.get(pk=row.payer_id)
        merchant_wallet = LedgerAccount.objects.get(pk=merchant.wallet_id)
        payer_wallet = payer.wallet
        postings = [ledger.credit(payer_wallet, amount)]
        if amount - fee_share > 0:
            postings.append(ledger.debit(merchant_wallet, amount - fee_share))
        if fee_share > 0:
            postings.append(ledger.debit(ledger.system("SYS-FEES"), fee_share))
        rid = new_id("re_")
        try:
            entry = ledger.post("refund", "استرداد من " + merchant.name, postings, f"refund:{row.id}:{idempotency_key}", None, {
                "payment": row.id, "refund": rid, "fee_minor": 0,
                "counterparty": {
                    "from": {"name": merchant.name, "wallet": merchant_wallet.number},
                    "to": {"name": mask_name(payer.name), "wallet": payer_wallet.number},
                },
            })
        except DomainError as e:
            if e.code == "insufficient_funds":
                raise DomainError("insufficient_funds", "رصيد التاجر لا يكفي للاسترداد.", 422)
            raise
        r = PaymentRefund.objects.create(id=rid, intent_id=row.id, amount_minor=amount, fee_returned_minor=fee_share,
                                         reason=reason, idempotency_key=idempotency_key, entry_id=entry.id)
        row.refunded_minor += amount
        row.save()
        webhooks.emit(merchant, row.api_key_id, "refund.succeeded", {**refund_api(r), "payment_refunded_minor": row.refunded_minor})
        return r


def expire_overdue():
    count = 0
    for intent in PaymentIntent.objects.filter(status="requires_payment", expires_at__lte=now()).order_by("created_at"):
        with transaction.atomic():
            row = PaymentIntent.objects.select_for_update().get(pk=intent.id)
            if row.status != "requires_payment":
                continue
            row.status, row.closed_at = "expired", now()
            row.save()
            if row.source == "api":
                webhooks.emit(row.merchant, row.api_key_id, "payment.expired", payment_api(row))
            count += 1
    return count


def _settle(payer, intent_id, ledger_key):
    intent = PaymentIntent.objects.select_for_update().select_related("merchant").get(pk=intent_id)
    _assert_payable(intent, payer)  # again, under the lock: one payer only
    merchant = intent.merchant
    wallet = payer.wallet
    locked = {a.id: a for a in LedgerAccount.objects.select_for_update().filter(id__in=[wallet.id, merchant.wallet_id]).order_by("id")}
    frm, to = locked[wallet.id], locked[merchant.wallet_id]
    amount = intent.amount_minor
    if frm.balance_minor < amount:
        raise DomainError("insufficient_funds", "الرصيد غير كافٍ.", 422)
    assert_can_send(User.objects.get(pk=payer.id), frm, amount)
    if to.status != "active":
        raise DomainError(*INACTIVE)
    fee = (amount * merchant.fee_bp + 5_000) // 10_000
    postings = [ledger.debit(frm, amount), ledger.credit(to, amount - fee)]
    if fee > 0:
        postings.append(ledger.credit(ledger.system("SYS-FEES"), fee))
    entry = ledger.post("payment", "دفع إلى " + merchant.name, postings, ledger_key, payer, {
        "payment": intent.id,
        "merchant_id": merchant.id,
        "reference": intent.merchant_reference,
        "fee_minor": 0,  # the customer pays no fee; the merchant's is in merchant_fee_minor
        "merchant_fee_minor": fee,
        "note": intent.description,
        "counterparty": {
            "from": {"name": mask_name(payer.name), "wallet": frm.number},
            "to": {"name": merchant.name, "wallet": to.number},
        },
    })
    t = now()
    intent.status, intent.payer_id, intent.entry_id, intent.fee_minor, intent.paid_at, intent.closed_at = "succeeded", payer.id, entry.id, fee, t, t
    intent.save()
    intent.entry = entry
    aml.check(payer, frm, entry, amount, "out")
    webhooks.emit(merchant, intent.api_key_id, "payment.succeeded", payment_api(intent))
    return intent


def _assert_payable(intent, payer):
    if intent.status == "succeeded":
        raise DomainError("payment_already_paid", "دُفع هذا الطلب مسبقاً.", 409)
    if not intent.is_payable():
        raise DomainError("payment_not_payable", "انتهت صلاحية طلب الدفع أو أُلغي.", 409)
    assert_active(intent.merchant)
    if intent.merchant.owner_id == payer.id:
        raise DomainError("self_payment", "لا يمكنك الدفع لحساب التاجر الخاص بك.", 422)
    if payer.wallet is None:
        raise DomainError("wallet_not_found", "لا توجد محفظة لهذا الحساب بعد.", 404)


# ---------------------------------------------------------------- mandates

def create_mandate(merchant, key, data, idempotency_key):
    assert_active(merchant)
    existing = PaymentMandate.objects.filter(merchant_id=merchant.id, idempotency_key=idempotency_key).first()
    if existing is not None:
        if existing.max_amount_minor != int(data["max_amount_minor"]) or existing.merchant_reference != data.get("reference"):
            raise DomainError("idempotency_conflict", "استُخدم مفتاح العملية نفسه لطلب مختلف.", 409)
        return existing
    assert_minimum(int(data["max_amount_minor"]))
    return PaymentMandate.objects.create(
        id=new_id("mnd_"), merchant_id=merchant.id, api_key_id=key.id if key else None, status="pending",
        max_amount_minor=int(data["max_amount_minor"]), currency=cfg("currency"), interval_days=int(data["interval_days"]),
        merchant_reference=data.get("reference"), description=data["description"], idempotency_key=idempotency_key,
        expires_at=now() + timedelta(minutes=int(cfg("payments.mandate_approval_minutes"))),
    )


def approve_mandate(payer, mandate, pin):
    if mandate.status == "active" and mandate.payer_id == payer.id:
        return mandate  # a retry
    _assert_approvable(mandate, payer)
    verify_pin(payer, pin)
    with transaction.atomic():
        row = PaymentMandate.objects.select_for_update().select_related("merchant").get(pk=mandate.id)
        _assert_approvable(row, payer)  # again, under the lock: one payer only
        row.status, row.payer_id, row.approved_at = "active", payer.id, now()
        row.save()
        audit.record("mandate.approved", row.merchant, {"mandate": row.id, "max_amount_minor": row.max_amount_minor}, payer)
        webhooks.emit(row.merchant, row.api_key_id, "mandate.approved", mandate_api(row))
        return row


def end_mandate(mandate, by, actor=None):
    with transaction.atomic():
        row = PaymentMandate.objects.select_for_update().select_related("merchant").get(pk=mandate.id)
        if row.status == "revoked":
            return row
        row.status, row.ended_by, row.ended_at = "revoked", by, now()
        row.save()
        audit.record("mandate.revoked", row.merchant, {"mandate": row.id, "by": by}, actor)
        webhooks.emit(row.merchant, row.api_key_id, "mandate.revoked", mandate_api(row))
        return row


def charge(mandate, key, data, idempotency_key):
    with transaction.atomic():
        # The lock makes retries and parallel charges of one mandate wait for each other.
        row = PaymentMandate.objects.select_for_update().select_related("merchant").get(pk=mandate.id)
        amount = int(data["amount_minor"])
        scoped = f"mandate:{idempotency_key}"
        done = PaymentIntent.objects.filter(merchant_id=row.merchant_id, idempotency_key=scoped).first()
        if done is not None:
            if done.mandate_id != row.id or done.amount_minor != amount:
                raise DomainError("idempotency_conflict", "استُخدم مفتاح العملية نفسه لعملية مختلفة.", 409)
            return done
        if row.status != "active":
            raise DomainError("mandate_inactive", "تفويض الخصم التلقائي غير مفعّل.", 409)
        if amount > row.max_amount_minor:
            raise DomainError("mandate_amount_exceeded", "المبلغ أكبر من الحد الذي وافق عليه العميل.", 422,
                              {"max_amount_minor": row.max_amount_minor})
        assert_minimum(amount)
        if row.last_charged_at is not None:
            nxt = row.last_charged_at + timedelta(days=row.interval_days)
            if nxt > now():
                raise DomainError("mandate_too_soon", "لم يحن موعد الخصم التالي بعد.", 409, {"next_charge_at": iso(nxt)})
        intent = charge_mandate(row, key, amount, data.get("reference"), data.get("description") or row.description, scoped)
        row.last_charged_at = now()
        row.save()
        return intent


def _assert_approvable(mandate, payer):
    if mandate.current_status() != "pending":
        raise DomainError("mandate_not_pending", "طلب التفويض هذا مغلق أو انتهت صلاحيته.", 409)
    assert_active(mandate.merchant)
    if mandate.merchant.owner_id == payer.id:
        raise DomainError("self_payment", "لا يمكنك الدفع لحساب التاجر الخاص بك.", 422)
    if payer.wallet is None:
        raise DomainError("wallet_not_found", "لا توجد محفظة لهذا الحساب بعد.", 404)


# ---------------------------------------------------------------- API objects

def payment_api(p, with_refunds=False):
    entry = p.entry if p.entry_id else None
    return {
        "id": p.id,
        "object": "payment",
        "status": p.status,
        "amount_minor": p.amount_minor,
        "currency": p.currency,
        "fee_minor": p.fee_minor,
        "net_minor": p.amount_minor - p.fee_minor if p.status == "succeeded" else None,
        "refunded_minor": p.refunded_minor,
        "reference": p.merchant_reference,
        "description": p.description,
        "source": p.source,
        "mandate": p.mandate_id,
        "qr_payload": p.qr_payload(),
        "ledger_reference": entry.reference if entry else None,
        "metadata": p.metadata,
        "expires_at": iso(p.expires_at),
        "paid_at": iso(p.paid_at),
        "created_at": iso(p.created_at),
        "refunds": [refund_api(r) for r in p.refunds.select_related("entry").order_by("created_at")] if with_refunds else None,
    }


def refund_api(r):
    return {
        "id": r.id,
        "object": "refund",
        "payment": r.intent_id,
        "amount_minor": r.amount_minor,
        "reason": r.reason,
        "ledger_reference": r.entry.reference if r.entry_id else None,
        "created_at": iso(r.created_at),
    }


def mandate_api(m):
    return {
        "id": m.id,
        "object": "mandate",
        "status": m.current_status(),
        "max_amount_minor": m.max_amount_minor,
        "currency": m.currency,
        "interval_days": m.interval_days,
        "reference": m.merchant_reference,
        "description": m.description,
        "qr_payload": f"{cfg('payments.link_scheme')}mandate/{m.id}",
        "ended_by": m.ended_by,
        "expires_at": iso(m.expires_at),
        "approved_at": iso(m.approved_at),
        "last_charged_at": iso(m.last_charged_at),
        "ended_at": iso(m.ended_at),
    }


def present_merchant(m, with_wallet=False):
    w = LedgerAccount.objects.filter(pk=m.wallet_id).first() if with_wallet and m.wallet_id else None
    return {
        "id": m.id,
        "name": m.name,
        "category": m.category,
        "category_label": cfg(f"merchants.categories.{m.category}"),
        "code": m.code,
        "qr_payload": m.qr_payload() if m.is_active() else None,
        "status": m.status,
        "status_label": Merchant.STATUS_LABELS[m.status],
        "status_reason": m.status_reason,
        "fee_bp": m.fee_bp,
        "wallet": {"number": w.number, "balance_minor": w.balance_minor, "status": w.status} if w else None,
        "created_at": iso(m.created_at),
    }


def present_key(k):
    return {
        "id": k.id,
        "name": k.name,
        "key_id": k.key_id,
        "secret_hint": k.key_id + "." + "•" * 8,
        "webhook_url": k.webhook_url,
        "last_used_at": iso(k.last_used_at),
        "revoked_at": iso(k.revoked_at),
        "created_at": iso(k.created_at),
    }


# ---------------------------------------------------------------- merchant API key auth

def authenticate_merchant_key(request):
    """`Authorization: Bearer {key_id}.{secret}`. Unknown, wrong and revoked keys get the same 401."""
    token = bearer(request._request) or ""
    key_id, _, secret = token.partition(".")
    key = MerchantApiKey.objects.select_related("merchant").filter(key_id=key_id).first() if key_id else None
    valid = key is not None and key.revoked_at is None and crypto.equals(key.secret_hash, MerchantApiKey.hash_secret(secret))
    if not valid:
        raise DomainError("invalid_api_key", "مفتاح الربط غير صالح.", 401)
    if not key.merchant.is_active():
        raise DomainError(*INACTIVE)
    if key.last_used_at is None or key.last_used_at < now() - timedelta(minutes=1):
        key.last_used_at = now()
        key.save()
    request._request.merchant_key = key
    request._request.merchant = key.merchant
    return key


# ---------------------------------------------------------------- views: merchant servers

MKEY = dict(auth=False, api_limit=False, merchant_key=True)
IDEM = lambda r: header(r._request, "Idempotency-Key")  # noqa: E731


def _my_intent(request, pid):
    return get_or_404(PaymentIntent.objects.select_related("entry", "merchant"), merchant_id=request._request.merchant.id, pk=pid)


def _api_create(request):
    data = validate(inputs(request), {
        "amount_minor": "required|integer|min:1|max:100000000000",
        "reference": "nullable|string|max:100",
        "description": "nullable|string|max:140",
        "expires_in_minutes": f"nullable|integer|min:1|max:{cfg('payments.max_ttl_minutes')}",
        "metadata": ["nullable", "array", "max:20", _metadata_values],
    })
    intent = create_payment(request._request.merchant, request._request.merchant_key, data, IDEM(request))
    return created(payment_api(intent))


def _metadata_values(value, data):
    items = value.values() if isinstance(value, dict) else value
    for v in items:
        if v is not None and (not isinstance(v, str) or len(v) > 200):
            return "The metadata field is invalid."
    return None


def _api_index(request):
    f = validate(inputs(request), {"reference": "nullable|string|max:100",
                                   "status": "nullable|in:requires_payment,succeeded,cancelled,expired"})
    qs = PaymentIntent.objects.filter(merchant_id=request._request.merchant.id).select_related("entry")
    if f.get("reference"):
        qs = qs.filter(merchant_reference=f["reference"])
    if f.get("status"):
        qs = qs.filter(status=f["status"])
    return paginated(Page(qs.order_by("-created_at"), request, 50), payment_api)


@endpoint("GET", "POST", idempotent=("POST",), **MKEY)
def api_payments_view(request):
    return _api_index(request) if request.method == "GET" else _api_create(request)


@endpoint("GET", **MKEY)
def api_payment_view(request, payment):
    return ok(payment_api(_my_intent(request, payment), with_refunds=True))


@endpoint("POST", **MKEY)
def api_cancel_view(request, payment):
    return ok(payment_api(cancel_payment(_my_intent(request, payment))))


@endpoint("POST", idempotent=True, **MKEY)
def api_refund_view(request, payment):
    data = validate(inputs(request), {"amount_minor": "required|integer|min:1", "reason": "required|string|min:3|max:255"})
    r = refund(_my_intent(request, payment), int(data["amount_minor"]), data["reason"], IDEM(request))
    return created(refund_api(r))


def _my_mandate(request, mid):
    return get_or_404(PaymentMandate, merchant_id=request._request.merchant.id, pk=mid)


@endpoint("POST", idempotent=True, **MKEY)
def api_mandates_view(request):
    data = validate(inputs(request), {
        "max_amount_minor": "required|integer|min:1|max:100000000000",
        "interval_days": "required|integer|min:1|max:366",
        "description": "required|string|max:140",
        "reference": "nullable|string|max:100",
    })
    m = create_mandate(request._request.merchant, request._request.merchant_key, data, IDEM(request))
    return created(mandate_api(m))


@endpoint("GET", **MKEY)
def api_mandate_view(request, mandate):
    return ok(mandate_api(_my_mandate(request, mandate)))


@endpoint("POST", **MKEY)
def api_mandate_cancel_view(request, mandate):
    return ok(mandate_api(end_mandate(_my_mandate(request, mandate), "merchant")))


@endpoint("POST", idempotent=True, **MKEY)
def api_mandate_charge_view(request, mandate):
    data = validate(inputs(request), {
        "amount_minor": "required|integer|min:1|max:100000000000",
        "reference": "nullable|string|max:100",
        "description": "nullable|string|max:140",
    })
    intent = charge(_my_mandate(request, mandate), request._request.merchant_key, data, IDEM(request))
    return created(payment_api(PaymentIntent.objects.select_related("entry").get(pk=intent.pk)))


# ---------------------------------------------------------------- views: paying customer

PAY = dict(verified=True, throttle="money")
PIN_MSG = {"pin.digits": "الرقم السري من 6 أرقام."}


def _pin(request):
    data = inputs(request)
    data["pin"] = phone.western_digits(str(data.get("pin") or "").strip()) or None
    return validate(data, {"pin": "required|string|digits:6"}, PIN_MSG)["pin"]


def _receipt(intent, user):
    entry = JournalEntry.objects.get(pk=intent.entry_id)
    ledger._load(entry)
    wallet = user.wallet
    mine = next((l for l in entry.lines_list() if wallet and l.account_id == wallet.id), None)
    return {
        "payment": intent.id,
        "reference": entry.reference,
        "merchant": Merchant.objects.get(pk=intent.merchant_id).name,
        "amount_minor": intent.amount_minor,
        "fee_minor": 0,
        "balance_after_minor": mine.balance_after_minor if mine else None,
        "paid_at": iso(intent.paid_at),
    }


def _show_intent(request, intent):
    row = get_or_404(PaymentIntent.objects.select_related("merchant"), pk=intent)
    return ok({
        "id": row.id,
        "merchant": {"name": row.merchant.name, "category": row.merchant.category},
        "amount_minor": row.amount_minor,
        "currency": row.currency,
        "description": row.description,
        "reference": row.merchant_reference,
        "status": row.status,
        "status_label": PaymentIntent.STATUS_LABELS[row.status],
        "payable": row.is_payable() and row.merchant.is_active(),
        "fee_minor": 0,
        "expires_at": iso(row.expires_at),
    })


def _pay_intent(request, intent):
    pin = _pin(request)
    row = get_or_404(PaymentIntent.objects.select_related("merchant", "entry"), pk=intent)
    paid = pay(request.user, row, pin, IDEM(request))
    return ok(_receipt(paid, request.user))


@endpoint("GET", "POST", idempotent=("POST",), **PAY)
def pay_intent_view(request, intent):
    return _show_intent(request, intent) if request.method == "GET" else _pay_intent(request, intent)


def _active_merchant(code):
    m = Merchant.objects.filter(code=code.upper()).first()
    if m is None or not m.is_active():
        raise DomainError("merchant_not_found", "لا يوجد تاجر فعّال بهذا الرمز.", 404)
    return m


@endpoint("GET", "POST", idempotent=("POST",), **PAY)
def pay_merchant_view(request, code):
    if request.method == "GET":
        m = _active_merchant(code)
        return ok({"code": m.code, "name": m.name, "category": m.category,
                   "category_label": cfg(f"merchants.categories.{m.category}")})
    pin = _pin(request)
    data = validate(inputs(request), {"amount_minor": "required|integer|min:1|max:100000000000",
                                      "note": "nullable|string|max:140"})
    paid = pay_merchant(request.user, _active_merchant(code), int(data["amount_minor"]), data.get("note"), pin, IDEM(request))
    return ok(_receipt(paid, request.user))


def present_customer_mandate(m):
    status = m.current_status()
    return {
        "id": m.id,
        "merchant": {"name": m.merchant.name, "category": m.merchant.category},
        "description": m.description,
        "reference": m.merchant_reference,
        "max_amount_minor": m.max_amount_minor,
        "currency": m.currency,
        "interval_days": m.interval_days,
        "status": status,
        "status_label": PaymentMandate.STATUS_LABELS[status],
        "approvable": status == "pending" and m.merchant.is_active(),
        "approved_at": iso(m.approved_at),
        "last_charged_at": iso(m.last_charged_at),
    }


def _visible_mandate(request, mid):
    """A request nobody has approved yet, or the customer's own."""
    return get_or_404(PaymentMandate.objects.select_related("merchant").filter(Q(payer__isnull=True) | Q(payer_id=request.user.id)), pk=mid)


@endpoint("GET", **PAY)
def my_mandates_view(request):
    from django.db.models import F
    rows = (PaymentMandate.objects.filter(payer_id=request.user.id).select_related("merchant")
            .annotate(_a=Case(When(status="active", then=Value(0)), default=Value(1), output_field=IntegerField()))
            .order_by("_a", F("approved_at").desc(nulls_first=True))[:50])
    return ok([present_customer_mandate(m) for m in rows])


@endpoint("GET", **PAY)
def my_mandate_view(request, mandate):
    return ok(present_customer_mandate(_visible_mandate(request, mandate)))


@endpoint("POST", **PAY)
def approve_mandate_view(request, mandate):
    pin = _pin(request)
    row = approve_mandate(request.user, _visible_mandate(request, mandate), pin)
    return ok(present_customer_mandate(PaymentMandate.objects.select_related("merchant").get(pk=row.pk)))


@endpoint("POST", **PAY)
def revoke_mandate_view(request, mandate):
    row = get_or_404(PaymentMandate, payer_id=request.user.id, pk=mandate)
    row = end_mandate(row, "customer", request.user)
    return ok(present_customer_mandate(PaymentMandate.objects.select_related("merchant").get(pk=row.pk)))


# ---------------------------------------------------------------- views: owner, from the app

OWNER = dict(verified=True)


def _mine(request):
    m = Merchant.objects.filter(owner_id=request.user.id).first()
    if m is None:
        raise DomainError("merchant_not_found", "لا يوجد حساب تاجر لهذا المستخدم.", 404)
    return m


def _find_payment(request, pid):
    """Another merchant's payment is simply not found."""
    return get_or_404(PaymentIntent.objects.select_related("entry", "merchant"), merchant_id=_mine(request).id, pk=pid)


@endpoint("POST", **OWNER)
def apply_view(request):
    data = validate(inputs(request), {
        "name": "required|string|min:3|max:120",
        "category": "required|in:" + ",".join(cfg("merchants.categories")),
    })
    return created(present_merchant(apply(request.user, data["name"], data["category"])))


@endpoint("GET", **OWNER)
def mine_view(request):
    return ok(present_merchant(_mine(request), with_wallet=True))


def _payments_index(request):
    qs = PaymentIntent.objects.filter(merchant_id=_mine(request).id).select_related("entry").order_by("-created_at")
    return paginated(Page(qs, request, 25), payment_api)


def _request_payment(request):
    from .shared import ratelimit
    from .shared.http import LIMITS
    for limit, keyf in LIMITS["money"]:
        ratelimit.hit(f"money:{keyf(request._request, {})}", limit)
    data = validate(inputs(request), {
        "amount_minor": "required|integer|min:1|max:100000000000",
        "description": "nullable|string|max:140",
    })
    intent = create_payment(_mine(request), None, {**data, "expires_in_minutes": int(cfg("payments.app_ttl_minutes"))},
                            "app:" + IDEM(request), "app")
    return created(payment_api(intent))


@endpoint("GET", "POST", idempotent=("POST",), **OWNER)
def mine_payments_view(request):
    return _payments_index(request) if request.method == "GET" else _request_payment(request)


@endpoint("GET", **OWNER)
def mine_payment_view(request, payment):
    return ok(payment_api(_find_payment(request, payment)))


@endpoint("POST", **OWNER)
def mine_cancel_view(request, payment):
    intent = _find_payment(request, payment)
    if intent.source != "app":
        raise DomainError("payment_not_cancellable", "هذا الطلب من نظام المتجر، ويُلغى منه.", 409)
    return ok(payment_api(cancel_payment(intent)))


@endpoint("POST", idempotent=True, throttle="money", **OWNER)
def mine_refund_view(request, payment):
    data = inputs(request)
    data["pin"] = phone.western_digits(str(data.get("pin") or "").strip()) or None
    data = validate(data, {
        "amount_minor": "required|integer|min:1",
        "reason": "required|string|min:3|max:255",
        "pin": "required|string|digits:6",
    })
    verify_pin(request.user, data["pin"])
    r = refund(_find_payment(request, payment), int(data["amount_minor"]), data["reason"], IDEM(request))
    return created(refund_api(r))


@endpoint("GET", **OWNER)
def settlement_view(request):
    def ymd(value, data):
        return None if re.fullmatch(r"\d{4}-\d{2}-\d{2}", str(value)) and _valid_date(value) else "The date field must match the format Y-m-d."
    date = validate(inputs(request), {"date": ["nullable", ymd]}).get("date") or local(now(), cfg("timezone")).strftime("%Y-%m-%d")
    return ok(settlement(_mine(request), date))


def _valid_date(value):
    try:
        datetime.strptime(value, "%Y-%m-%d")
        return True
    except ValueError:
        return False


@endpoint("POST", idempotent=True, throttle="money", **OWNER)
def payout_view(request):
    data = inputs(request)
    data["pin"] = phone.western_digits(str(data.get("pin") or "").strip()) or None
    data = validate(data, {"amount_minor": "required|integer|min:1", "pin": "required|string|digits:6"})
    entry = payout(request.user, _mine(request), int(data["amount_minor"]), data["pin"], IDEM(request))
    return created({"reference": entry.reference, "amount_minor": int(data["amount_minor"]), "posted_at": iso(entry.posted_at)})


def _keys_index(request):
    keys = MerchantApiKey.objects.filter(merchant_id=_mine(request).id).order_by("-id")
    return ok([present_key(k) for k in keys])


def _create_key(request):
    from .shared import ratelimit
    from .shared.http import LIMITS
    for limit, keyf in LIMITS["pin"]:
        ratelimit.hit(f"pin:{keyf(request._request, {})}", limit)
    data = validate(inputs(request), {"name": "required|string|min:2|max:60", "webhook_url": "nullable|url|max:255"})
    key, secret, webhook_secret = create_key(request.user, _mine(request), data["name"], data.get("webhook_url"))
    # Shown once. Store them on your server; we keep only a hash of the secret.
    return created({**present_key(key), "secret": secret, "webhook_secret": webhook_secret})


@endpoint("GET", "POST", **OWNER)
def keys_view(request):
    return _keys_index(request) if request.method == "GET" else _create_key(request)


@endpoint("DELETE", **OWNER)
def revoke_key_view(request, key):
    row = get_or_404(MerchantApiKey.objects.select_related("merchant"), merchant_id=_mine(request).id, pk=int_id(key))
    return ok(present_key(revoke_key(request.user, row)))


# ---------------------------------------------------------------- views: staff

REVIEW = dict(permission="merchants.review")


def present_admin(m):
    o = User.objects.get(pk=m.owner_id)
    return {**present_merchant(m, with_wallet=True),
            "owner": {"id": o.id, "name": o.name, "phone": o.phone, "kyc_level": int(o.kyc_level)}}


@endpoint("GET", **REVIEW)
def admin_index_view(request):
    status = validate(inputs(request), {"status": "nullable|in:pending,active,suspended,rejected"}).get("status") or "pending"
    return paginated(Page(Merchant.objects.filter(status=status).order_by("id"), request, 25), present_admin)


def _merchant(mid):
    return get_or_404(Merchant, pk=int_id(mid))


@endpoint("POST", **REVIEW)
def admin_approve_view(request, merchant):
    m = _merchant(merchant)
    fee = validate(inputs(request), {"fee_bp": "nullable|integer|min:0|max:1000"}).get("fee_bp")
    return ok(present_admin(approve(request.user, m, int(fee) if fee is not None else None)))


def _status_view(action):
    @endpoint("POST", **REVIEW)
    def view(request, merchant):
        m = _merchant(merchant)
        rule = ("nullable" if action == "reinstate" else "required") + "|string|min:5|max:255"
        reason = validate(inputs(request), {"reason": rule}).get("reason")
        return ok(present_admin(set_status(request.user, m, action, reason)))
    return view


admin_reject_view = _status_view("reject")
admin_suspend_view = _status_view("suspend")
admin_reinstate_view = _status_view("reinstate")
