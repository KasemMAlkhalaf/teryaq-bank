"""Wallets: KYC limits, fees, recipients, and the customer's own wallet (was Modules/Wallets)."""
import re
from datetime import timedelta

from django.db import connection

from .conf import cfg
from .ledger import ENTRY_TYPES, is_valid_wallet_number, present_line
from .models import ACCOUNT_STATUS_LABELS, LedgerAccount, User
from .shared import phone
from .shared.clock import iso, now, parse_date, start_of_day_in
from .shared.errors import DomainError
from .shared.http import endpoint, inputs
from .shared.responses import Page, ok, paginated
from .shared.validation import validate


# ---------------------------------------------------------------- fees

def fee_for(operation, amount):
    rule = cfg(f"fees.{operation}")
    if rule is None:
        raise ValueError(f"No fee rule for [{operation}].")
    if int(rule["bp"]) == 0:
        return 0
    fee = (amount * int(rule["bp"]) + 5_000) // 10_000  # rounded half up
    return max(int(rule["min_minor"]), min(int(rule["max_minor"]), fee))


# ---------------------------------------------------------------- limits

def for_level(level):
    levels = cfg("kyc.levels")
    return levels.get(int(level), levels[0])


def usage(wallet):
    """Minor units already sent today / this month (Damascus time). Reversal credits give allowance back."""
    tz = cfg("timezone")
    day, month = start_of_day_in(tz), start_of_day_in(tz, months=True)
    with connection.cursor() as c:
        c.execute("""
            SELECT COALESCE(SUM(CASE WHEN v.posted_at >= %s THEN v.amount END), 0),
                   COALESCE(SUM(v.amount), 0)
            FROM (
              SELECT e.posted_at,
                     CASE WHEN l.direction = 'debit' AND e.type <> 'reversal' THEN l.amount_minor
                          WHEN l.direction = 'credit' AND e.type = 'reversal' THEN -l.amount_minor
                          ELSE 0 END AS amount
              FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
              WHERE l.account_id = %s AND e.posted_at >= %s
            ) v""", [day, wallet.id, month])
        d, m = c.fetchone()
    return {"day": max(0, int(d)), "month": max(0, int(m))}


def remaining(user, wallet):
    limits = for_level(user.kyc_level)
    u = usage(wallet)
    return {
        "daily_out_minor": max(0, limits["daily_out_minor"] - u["day"]),
        "monthly_out_minor": max(0, limits["monthly_out_minor"] - u["month"]),
        "balance_room_minor": max(0, limits["max_balance_minor"] - wallet.balance_minor),
    }


def assert_can_send(user, wallet, total):
    """[total] = amount + fee leaving the wallet. Call after the wallet row is locked."""
    if not user.is_active():
        raise DomainError("account_suspended", "حسابك موقوف. تواصل مع الدعم.", 403)
    if wallet.status != "active":
        raise DomainError("account_frozen", "محفظتك مجمّدة ولا تقبل عمليات. تواصل مع الدعم.", 409)
    if user.on_security_hold():
        from .shared.clock import local
        until = local(user.security_hold_until, cfg("timezone")).strftime("%Y-%m-%d %H:%M")
        raise DomainError("security_hold",
                          f"حفاظاً على أمانك بعد إعادة تعيين كلمة المرور أو الرقم السري، لا يمكن إرسال أموال قبل {until}.",
                          403, {"until": iso(user.security_hold_until)})
    limits = for_level(user.kyc_level)
    u = usage(wallet)
    if limits["daily_out_minor"] < u["day"] + total:
        raise DomainError("limit_daily", "تجاوزت الحد اليومي لمستوى توثيقك. وثّق هويتك لرفع الحد.", 422, {
            "limit_minor": limits["daily_out_minor"], "remaining_minor": max(0, limits["daily_out_minor"] - u["day"])})
    if limits["monthly_out_minor"] < u["month"] + total:
        raise DomainError("limit_monthly", "تجاوزت الحد الشهري لمستوى توثيقك. وثّق هويتك لرفع الحد.", 422, {
            "limit_minor": limits["monthly_out_minor"], "remaining_minor": max(0, limits["monthly_out_minor"] - u["month"])})


def assert_can_receive(wallet, amount):
    if wallet.status != "active":
        raise DomainError("recipient_unavailable", "لا يمكن استقبال أموال في هذه المحفظة حالياً.", 409)
    level = int(wallet.owner.kyc_level) if wallet.owner_id else 0
    if wallet.balance_minor + amount > for_level(level)["max_balance_minor"]:
        raise DomainError("recipient_limit", "لا تتسع محفظة المستلم لهذا المبلغ حسب مستوى توثيقه.", 422)


def assert_minimum(amount):
    m = int(cfg("min_amount_minor"))
    if amount < m:
        raise DomainError("amount_too_small", f"المبلغ أقل من الحد الأدنى ({round(m / 100):,} ل.س).", 422)


# ---------------------------------------------------------------- recipients

def resolve_recipient(to):
    digits = re.sub(r"[\s\-]", "", phone.western_digits(str(to).strip()))
    if re.fullmatch(r"70\d{10}", digits):
        if not is_valid_wallet_number(digits):
            raise DomainError("wallet_number_invalid", "رقم المحفظة غير صحيح، تحقق منه.", 422)
        wallet = LedgerAccount.objects.select_related("owner").filter(number=digits, type="customer_wallet").first()
    else:
        p = phone.normalize(digits)
        if not p:
            raise DomainError("recipient_invalid", "أدخل رقم موبايل سوري أو رقم محفظة.", 422)
        user = User.objects.filter(phone=p).first()
        wallet = (LedgerAccount.objects.select_related("owner").filter(owner_id=user.id, type="customer_wallet").first()
                  if user else None)
    if wallet is None or wallet.owner_id is None or not wallet.owner.is_active():
        raise DomainError("recipient_not_found", "لا توجد محفظة ترياق بنك بهذا الرقم.", 404)
    return wallet


def mask_name(name):
    """"سارة محمود" -> "سارة م.": enough to confirm, not enough to collect names."""
    name = name or ""
    parts = name.strip().split()
    # Demo names look like "عميل تجريبي - رامي": use the part after the dash.
    if " - " in name:
        parts = name.split(" - ", 1)[1].strip().split()
    first = parts[0] if parts else ""
    last = parts[-1][:1] + "." if len(parts) > 1 else ""
    return f"{first} {last}".strip()


# ---------------------------------------------------------------- views

def present_wallet(wallet, user):
    level = int(user.kyc_level)
    limits = cfg(f"kyc.levels.{level}")
    return {
        "number": wallet.number,
        "number_display": wallet.formatted_number(),
        "currency": wallet.currency,
        "balance_minor": wallet.balance_minor,
        "status": wallet.status,
        "status_label": ACCOUNT_STATUS_LABELS[wallet.status],
        "kyc": {
            "level": level,
            "label": limits["label_ar"],
            "limits": {k: limits[k] for k in ("max_balance_minor", "daily_out_minor", "monthly_out_minor")},
        },
        "pin_set": user.has_pin(),
        "security_hold_until": iso(user.security_hold_until) if user.on_security_hold() else None,
        "opened_at": iso(wallet.created_at),
    }


def own_wallet(user):
    wallet = user.wallet
    if wallet is None:
        raise DomainError("wallet_not_found", "لا توجد محفظة لهذا الحساب بعد.", 404)
    return wallet


@endpoint("GET", verified=True)
def wallet_view(request):
    return ok(present_wallet(own_wallet(request.user), request.user))


@endpoint("GET", verified=True)
def transactions_view(request):
    f = validate(inputs(request), {
        "type": "nullable|in:" + ",".join(ENTRY_TYPES),
        "from": "nullable|date",
        "to": "nullable|date|after_or_equal:from",
        "per_page": "nullable|integer|min:1|max:100",
    })
    wallet = own_wallet(request.user)
    qs = wallet.lines.select_related("entry", "account")
    if f.get("type"):
        qs = qs.filter(entry__type=f["type"])
    if f.get("from"):
        qs = qs.filter(created_at__gte=parse_date(f["from"]))
    if f.get("to"):
        qs = qs.filter(created_at__lt=parse_date(f["to"]) + timedelta(days=1))
    return paginated(Page(qs.order_by("-id"), request, f.get("per_page") or 20), present_line)
