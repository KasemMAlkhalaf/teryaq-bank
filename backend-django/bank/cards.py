"""Virtual cards on the customer's wallet (was Modules/Cards, ADR-12).

The issuer partner asks us to authorize each purchase. An approval is one entry:
wallet -> SYS-CARD-SETTLEMENT. Each authorization id is answered once.
"""
import json
import re
import secrets
import string
import time
from dataclasses import dataclass

from django.db import IntegrityError, transaction
from django.db.models import Sum

from . import aml, ledger
from .conf import cfg
from .identity import verify_pin
from .models import Card, CardTransaction, JournalEntry, LedgerAccount, User
from .shared import audit, crypto, phone
from .shared.clock import iso, now, start_of_day_in
from .shared.errors import DomainError, NotFound
from .shared.http import endpoint, get_or_404, inputs, int_id
from .shared.responses import created, json_response, ok
from .shared.validation import validate
from .wallets import assert_can_send
from .webhooks import signature


@dataclass(frozen=True)
class IssuedCard:
    token: str
    brand: str
    last4: str
    exp_month: int
    exp_year: int


class FakeCardIssuer:
    def issue_virtual(self, holder_name, our_customer_ref):
        t = now()
        token = "demo_card_" + "".join(secrets.choice(string.ascii_letters + string.digits) for _ in range(20)).lower()
        return IssuedCard(token, "DEMO", f"{secrets.randbelow(10000):04d}", t.month, t.year + 3)

    def set_status(self, token, status):
        pass  # the demo issuer asks us for every authorization anyway


def issuer():
    if cfg("cards.issuer_driver") != "fake":
        raise ValueError(f"Unknown CARD_ISSUER_DRIVER [{cfg('cards.issuer_driver')}].")
    return FakeCardIssuer()


def issue(user, pin):
    c = cfg("cards")
    if not c["enabled"]:
        raise DomainError("cards_unavailable", "البطاقات غير متاحة حالياً.", 403)
    if int(user.kyc_level) < int(c["min_kyc_level"]):
        raise DomainError("kyc_level_2_required", "وثّق هويتك (المستوى 2) لتحصل على بطاقة.", 403)
    if Card.objects.filter(user_id=user.id).exclude(status="closed").count() >= int(c["max_active_per_user"]):
        raise DomainError("card_limit", "لديك العدد الأقصى من البطاقات.", 409)
    wallet = user.wallet
    if wallet is None:
        raise DomainError("wallet_not_found", "لا توجد محفظة لهذا الحساب بعد.", 404)
    verify_pin(user, pin)
    issued = issuer().issue_virtual(user.name[:60], f"u{user.id}")
    with transaction.atomic():
        card = Card.objects.create(
            user_id=user.id, wallet_id=wallet.id, issuer_token=issued.token, brand=issued.brand, last4=issued.last4,
            exp_month=issued.exp_month, exp_year=issued.exp_year, holder_name=user.name[:60], status="active",
            daily_limit_minor=int(c["default_daily_limit_minor"]),
        )
        audit.record("card.issued", card, {"last4": card.last4}, user)
        return card


def set_status(card, action, actor):
    to = {"freeze": "frozen", "unfreeze": "active", "close": "closed"}[action]
    if card.status == "closed" or (action == "freeze" and card.status != "active") or (action == "unfreeze" and card.status != "frozen"):
        raise DomainError("card_status", "لا يمكن تنفيذ هذا على حالة البطاقة الحالية.", 409)
    issuer().set_status(card.issuer_token, to)
    card.status = to
    card.save()
    audit.record(f"card.{action}", card, {"last4": card.last4}, actor)
    return card


def authorize(a):
    existing = CardTransaction.objects.filter(authorization_id=a["authorization_id"]).first()
    if existing is not None:
        return _answer(existing)
    card = Card.objects.filter(issuer_token=a["card_token"]).first()
    if card is None:
        raise DomainError("card_unknown", "Unknown card.", 404)
    try:
        with transaction.atomic():
            wallet = LedgerAccount.objects.select_for_update().get(pk=card.wallet_id)
            card = Card.objects.select_for_update().get(pk=card.id)
            user = User.objects.get(pk=card.user_id)
            amount = int(a["amount_minor"])
            if a["currency"] != wallet.currency:
                decline = "currency_not_supported"
            elif card.status != "active":
                decline = "card_inactive"
            elif wallet.balance_minor < amount:
                decline = "insufficient_funds"
            elif _spent_today(card) + amount > card.daily_limit_minor:
                decline = "card_daily_limit"
            else:
                decline = None
            if decline is None:
                try:
                    assert_can_send(user, wallet, amount)
                except DomainError as e:
                    decline = e.code
            if decline is not None:
                tx = _record(card, a, "declined", decline, None)
            else:
                merchant = a["merchant_name"][:80]
                entry = ledger.post("payment", "شراء بالبطاقة: " + merchant, [
                    ledger.debit(wallet, amount), ledger.credit(ledger.system("SYS-CARD-SETTLEMENT"), amount),
                ], f"card-auth:{a['authorization_id']}", None, {
                    "card": card.last4, "authorization_id": a["authorization_id"], "fee_minor": 0,
                    "counterparty": {"to": {"name": merchant, "wallet": "بطاقة •••• " + card.last4}},
                })
                aml.check(user, wallet, entry, amount, "out")
                tx = _record(card, a, "approved", None, entry.id)
    except IntegrityError:
        # The same authorization arrived twice at once: give the first answer.
        tx = CardTransaction.objects.get(authorization_id=a["authorization_id"])
    return _answer(tx)


def reverse(authorization_id):
    with transaction.atomic():
        tx = CardTransaction.objects.select_for_update().filter(authorization_id=authorization_id).first()
        if tx is None:
            raise NotFound()
        if tx.status != "approved":
            return tx  # declined: nothing to undo; reversed: already done
        reversal = ledger.reverse(JournalEntry.objects.get(pk=tx.entry_id), "إلغاء عملية بطاقة",
                                  idempotency_key=f"card-reversal:{authorization_id}")
        tx.status, tx.reversal_entry_id = "reversed", reversal.id
        tx.save()
        return tx


def _spent_today(card):
    since = start_of_day_in(cfg("timezone"))
    return int(CardTransaction.objects.filter(card_id=card.id, status="approved", created_at__gte=since)
               .aggregate(s=Sum("amount_minor"))["s"] or 0)


def _record(card, a, status, decline, entry_id):
    return CardTransaction.objects.create(
        card_id=card.id, authorization_id=a["authorization_id"], amount_minor=int(a["amount_minor"]),
        merchant_name=a["merchant_name"][:120], merchant_category=a.get("merchant_category"),
        status=status, decline_code=decline, entry_id=entry_id,
    )


def _answer(tx):
    return {"approved": tx.status != "declined", "decline_code": tx.decline_code, "authorization_id": tx.authorization_id}


def card_api(c):
    return {
        "id": c.id,
        "brand": c.brand,
        "last4": c.last4,
        "masked": "•••• •••• •••• " + c.last4,
        "expiry": f"{c.exp_month:02d}/{c.exp_year % 100:02d}",
        "holder_name": c.holder_name,
        "status": c.status,
        "status_label": Card.STATUS_LABELS[c.status],
        "daily_limit_minor": c.daily_limit_minor,
        "created_at": iso(c.created_at),
    }


TX_LABELS = {"approved": "مقبولة", "declined": "مرفوضة", "reversed": "أُلغيت وأعيد المبلغ"}


def tx_api(t):
    return {
        "id": t.id,
        "amount_minor": t.amount_minor,
        "merchant_name": t.merchant_name,
        "status": t.status,
        "status_label": TX_LABELS[t.status],
        "decline_reason": CardTransaction.DECLINES.get(t.decline_code, t.decline_code) if t.decline_code else None,
        "created_at": iso(t.created_at),
    }


def verify_signature(header, body, secret, tolerance=300):
    if not header or not secret:
        return False
    m = re.fullmatch(r"t=(\d+),v1=([0-9a-f]{64})", header)
    if not m or abs(int(time.time()) - int(m.group(1))) > tolerance:
        return False
    return crypto.equals(signature(secret, int(m.group(1)), body), header)


# ---------------------------------------------------------------- views

MONEY = dict(verified=True, throttle="money")
ACTION = {"action": "required|in:freeze,unfreeze,close"}


def _index(request):
    cards = Card.objects.filter(user_id=request.user.id).exclude(status="closed").order_by("id")
    return ok([card_api(c) for c in cards], {"enabled": bool(cfg("cards.enabled")), "min_kyc_level": int(cfg("cards.min_kyc_level"))})


def _store(request):
    data = inputs(request)
    data["pin"] = phone.western_digits(str(data.get("pin") or "").strip()) or None
    pin = validate(data, {"pin": "required|string|digits:6"}, {"pin.digits": "الرقم السري من 6 أرقام."})["pin"]
    return created(card_api(issue(request.user, pin)))


@endpoint("GET", "POST", **MONEY)
def cards_view(request):
    return _index(request) if request.method == "GET" else _store(request)


def _own(request, card_id):
    card = get_or_404(Card, pk=int_id(card_id))
    if card.user_id != request.user.id:
        raise DomainError("not_found", "العنصر المطلوب غير موجود.", 404)
    return card


@endpoint("POST", **MONEY)
def status_view(request, card):
    c = _own(request, card)
    action = validate(inputs(request), ACTION)["action"]
    return ok(card_api(set_status(c, action, request.user)))


@endpoint("GET", **MONEY)
def transactions_view(request, card):
    c = _own(request, card)
    return ok([tx_api(t) for t in c.transactions.order_by("-id")[:50]])


@endpoint("GET", permission="users.view")
def admin_index_view(request):
    user_id = int(validate(inputs(request), {"user_id": "required|integer"})["user_id"])
    out = []
    for c in Card.objects.filter(user_id=user_id).order_by("id"):
        out.append({**card_api(c), "transactions": [tx_api(t) for t in c.transactions.order_by("-id")[:10]]})
    return ok(out)


@endpoint("POST", permission="accounts.freeze")
def admin_status_view(request, card):
    c = get_or_404(Card, pk=int_id(card))
    action = validate(inputs(request), ACTION)["action"]
    return ok(card_api(set_status(c, action, request.user)))


@endpoint("POST", auth=False, api_limit=False)
def issuer_events_view(request):
    raw = request._request.body.decode("utf-8", "replace")
    if not verify_signature(request._request.META.get("HTTP_ISSUER_SIGNATURE"), raw, str(cfg("cards.webhook_secret") or "")):
        return json_response({"error": {"code": "bad_signature", "message": "Invalid signature."}}, 401)
    try:
        event = json.loads(raw) or {}
    except ValueError:
        event = {}
    event = event if isinstance(event, dict) else {}
    data = event.get("data") or {}
    kind = event.get("type")
    if kind == "authorization.request":
        return json_response({"data": authorize({
            "authorization_id": str(data.get("authorization_id") or ""),
            "card_token": str(data.get("card_token") or ""),
            "amount_minor": int(data.get("amount_minor") or 0),
            "currency": str(data.get("currency") or ""),
            "merchant_name": str(data.get("merchant_name") or ""),
            "merchant_category": data.get("merchant_category"),
        })})
    if kind == "authorization.reversal":
        return json_response({"data": {"status": reverse(str(data.get("authorization_id") or "")).status}})
    return json_response({"error": {"code": "unknown_event", "message": "Unknown event type."}}, 422)
