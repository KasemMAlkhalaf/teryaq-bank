"""Identity: registration, two-step sign-in, PIN, password, roles (was Modules/Identity)."""
import secrets
import uuid
from datetime import timedelta

from django.conf import settings
from django.db import transaction

from .conf import cfg
from .models import AuditLog, LoginChallenge, PersonalAccessToken, Role, RoleUser, User, VerificationCode
from .shared import audit, crypto, phone, sms
from .shared.audit import client_ip
from .shared.auth import issue_token
from .shared.clock import iso, now
from .shared.errors import DomainError, Forbidden, NotFound, ValidationFailed
from .shared.http import endpoint, get_or_404, inputs, int_id, merge
from .shared.request_context import current_request
from .shared.responses import Page, no_content, ok, paginated
from .shared.validation import PASSWORD, PASSWORD_MESSAGES, validate

# ---------------------------------------------------------------- permissions

USERS_VIEW = "users.view"
USERS_MANAGE = "users.manage"
KYC_REVIEW = "kyc.review"
LEDGER_VIEW = "ledger.view"
ACCOUNTS_FREEZE = "accounts.freeze"
LEDGER_ADJUST = "ledger.adjust"
LEDGER_APPROVE = "ledger.approve"
AGENTS_MANAGE = "agents.manage"
AGENT_PORTAL = "agent.portal"
MERCHANTS_REVIEW = "merchants.review"
AML_REVIEW = "aml.review"
SETTINGS_MANAGE = "settings.manage"
AUDIT_VIEW = "audit.view"
SUPPORT_HANDLE = "support.handle"

PERMISSIONS = {
    USERS_VIEW: "عرض العملاء",
    USERS_MANAGE: "إدارة المستخدمين وإيقافهم",
    KYC_REVIEW: "مراجعة وثائق الهوية ومستويات التوثيق",
    LEDGER_VIEW: "عرض الحسابات والقيود",
    ACCOUNTS_FREEZE: "تجميد الحسابات وفكّ تجميدها",
    LEDGER_ADJUST: "طلب قيود التصحيح وتمويل الوكلاء",
    LEDGER_APPROVE: "اعتماد طلبات الآخرين على الدفتر",
    AGENTS_MANAGE: "إدارة شبكة الوكلاء",
    AGENT_PORTAL: "الإيداع والسحب النقدي كوكيل",
    MERCHANTS_REVIEW: "مراجعة التجار وتحديد رسومهم",
    AML_REVIEW: "مراجعة تنبيهات مكافحة غسل الأموال",
    SETTINGS_MANAGE: "إعدادات البنك",
    AUDIT_VIEW: "سجل العمليات",
    SUPPORT_HANDLE: "خدمة العملاء",
}

ROLES = ["customer", "agent", "support", "compliance", "finance", "admin", "super_admin"]
ROLE_PERMISSIONS = {
    "customer": [],
    "agent": [AGENT_PORTAL],
    "support": [USERS_VIEW, LEDGER_VIEW, SUPPORT_HANDLE],
    "compliance": [USERS_VIEW, LEDGER_VIEW, KYC_REVIEW, AML_REVIEW, MERCHANTS_REVIEW, ACCOUNTS_FREEZE, AUDIT_VIEW],
    "finance": [USERS_VIEW, LEDGER_VIEW, LEDGER_ADJUST, LEDGER_APPROVE, AGENTS_MANAGE, AUDIT_VIEW],
    "admin": [p for p in PERMISSIONS if p not in (SETTINGS_MANAGE, AGENT_PORTAL)],
    "super_admin": [],
}
ROLE_LABELS = {
    "customer": ("عميل", "Customer"),
    "agent": ("وكيل", "Agent"),
    "support": ("خدمة العملاء", "Support"),
    "compliance": ("الامتثال", "Compliance"),
    "finance": ("المالية", "Finance"),
    "admin": ("مدير", "Administrator"),
    "super_admin": ("مدير عام", "Super administrator"),
}

CODE_MESSAGES = {
    "login": "رمز الدخول إلى ترياق بنك: {code}\nصالح {minutes} دقائق. لن نطلبه منك أبداً باتصال أو رسالة؛ لا تشاركه مع أحد.",
    "password_reset": "رمز استعادة كلمة المرور في ترياق بنك: {code}\nصالح {minutes} دقائق. إذا لم تطلبه فتواصل معنا فوراً.",
    "pin_reset": "رمز تغيير الرقم السري للعمليات في ترياق بنك: {code}\nصالح {minutes} دقائق. إذا لم تطلبه فتواصل معنا فوراً.",
}

CODE_INVALID = ("code_invalid", "الرمز غير صحيح أو انتهت صلاحيته.", 422)


# ---------------------------------------------------------------- verification codes

def exposes_codes():
    """Return SMS codes in responses (meta.dev_code) only where no real SMS is sent."""
    return settings.APP_ENV in ("local", "testing", "demo") and not sms.sender().delivers_to_phones


def _code_hash(phone_number, purpose, code):
    return crypto.hmac(f"{phone_number}|{purpose}|{code}")


def send_code(phone_number, purpose):
    c = cfg("verification")
    t = now()
    recent = list(VerificationCode.objects.filter(phone=phone_number, purpose=purpose, created_at__gt=t - timedelta(hours=1))
                  .order_by("-created_at").values_list("created_at", flat=True))
    if recent:
        wait = c["resend_seconds"] - int((t - recent[0]).total_seconds())
        if wait > 0:
            raise DomainError("code_cooldown", f"انتظر {wait} ثانية قبل طلب رمز جديد.", 429, {"retry_after": wait})
    if len(recent) >= c["max_per_hour"]:
        raise DomainError("code_limit", "طلبت رموزاً كثيرة. حاول بعد ساعة.", 429)
    code = f"{secrets.randbelow(1_000_000):06d}"
    with transaction.atomic():
        VerificationCode.objects.filter(phone=phone_number, purpose=purpose, consumed_at__isnull=True, expires_at__gt=t).update(expires_at=t)
        VerificationCode.objects.create(
            phone=phone_number, purpose=purpose, code_hash=_code_hash(phone_number, purpose, code),
            expires_at=t + timedelta(minutes=c["ttl_minutes"]), ip_address=client_ip(current_request()),
        )
    sms.sender().send(phone_number, CODE_MESSAGES[purpose].format(code=code, minutes=c["ttl_minutes"]))
    return code


def verify_code(phone_number, purpose, code):
    max_attempts = cfg("verification.max_attempts")
    with transaction.atomic():
        row = (VerificationCode.objects.select_for_update()
               .filter(phone=phone_number, purpose=purpose, consumed_at__isnull=True, expires_at__gt=now())
               .order_by("-id").first())
        if row is None:
            result = "invalid"
        elif row.attempts >= max_attempts:
            result = "locked"
        elif not crypto.equals(row.code_hash, _code_hash(phone_number, purpose, code)):
            row.attempts += 1
            row.save(update_fields=["attempts"])
            result = "locked" if row.attempts >= max_attempts else "invalid"
        else:
            row.consumed_at = now()
            row.save(update_fields=["consumed_at"])
            result = "ok"
    if result == "locked":
        raise DomainError("code_locked", "تجاوزت عدد المحاولات. اطلب رمزاً جديداً.", 429)
    if result != "ok":
        raise DomainError(*CODE_INVALID)


# ---------------------------------------------------------------- auth service

_DUMMY_HASH = None


def register(data):
    with transaction.atomic():
        user = User(name=data["name"], phone=data["phone"], email=data.get("email"), locale=data.get("locale") or "ar",
                    status=User.STATUS_ACTIVE, kyc_level=0)
        user.set_password(data["password"])
        user.save()
        user.assign_role("customer")
        return user


def check_password(phone_number, password):
    global _DUMMY_HASH
    user = User.objects.filter(phone=phone_number).first()
    if _DUMMY_HASH is None:
        _DUMMY_HASH = crypto.hash_password("teryaq-bank-timing-guard")
    valid = crypto.check_password(password, user.password if user else _DUMMY_HASH)
    if user is None or not valid:
        raise DomainError("invalid_credentials", "رقم الهاتف أو كلمة المرور غير صحيحة.", 401)
    if not user.is_active():
        raise DomainError("account_suspended", "حسابك موقوف. تواصل مع الدعم.", 403)
    return user


def start_challenge(user, device, ip):
    code, sent = None, True
    try:
        code = send_code(user.phone, "login")
    except DomainError as e:
        if e.code != "code_cooldown":
            raise
        sent = False
    challenge = LoginChallenge.objects.create(
        id=uuid.uuid4(), user_id=user.id, device=(device or "")[:100] or None, ip_address=ip,
        expires_at=now() + timedelta(minutes=cfg("login_challenge_minutes")),
    )
    return challenge, code, sent


def complete_challenge(challenge_id, code):
    challenge = (LoginChallenge.objects.select_related("user")
                 .filter(pk=challenge_id, completed_at__isnull=True, expires_at__gt=now()).first())
    if challenge is None or not challenge.user.is_active():
        raise DomainError(*CODE_INVALID)
    user = challenge.user
    verify_code(user.phone, "login", code)
    with transaction.atomic():
        claimed = LoginChallenge.objects.filter(pk=challenge.id, completed_at__isnull=True).update(completed_at=now())
        if claimed == 0:
            raise DomainError(*CODE_INVALID)
        user.last_login_at = now()
        user.save(update_fields=["last_login_at"])
        mark_phone_verified(user)
        audit.record("auth.login", user, {"device": challenge.device}, user)
        return user


def mark_phone_verified(user):
    if user.phone_verified_at is not None:
        return
    user.phone_verified_at = now()
    user.kyc_level = max(1, int(user.kyc_level))
    user.save(update_fields=["phone_verified_at", "kyc_level"])
    audit.record("auth.phone_verified", user, actor=user)
    # PhoneVerified -> the Wallets module opens a customer's wallet.
    if user.has_role("customer"):
        from .ledger import open_wallet
        open_wallet(user)


# ---------------------------------------------------------------- PIN

def pin_is_weak(pin):
    if len(set(pin)) == 1:
        return True
    return pin in "0123456789" or pin in "9876543210"


def _weak():
    return DomainError("pin_weak", "الرقم السري سهل التخمين. تجنّب الأرقام المتكررة أو المتسلسلة.", 422)


def set_pin(user, pin, current):
    changing = user.has_pin()
    if changing:
        if not current:
            raise DomainError("current_pin_required", "أدخل الرقم السري الحالي.", 422)
        verify_pin(user, current)
    _store_pin(user, pin)
    audit.record("auth.pin_changed" if changing else "auth.pin_set", user, actor=user)


def verify_pin(user, pin):
    max_attempts = cfg("pin.max_attempts")
    with transaction.atomic():
        row = User.objects.select_for_update().get(pk=user.id)
        t = now()
        if row.pin_hash is None:
            result = "not_set"
        elif row.pin_locked_until is not None and row.pin_locked_until > t:
            result = "locked"
        elif not crypto.check_password(pin, row.pin_hash):
            attempts = row.pin_failed_attempts + 1
            if attempts >= max_attempts:
                row.pin_failed_attempts = 0
                row.pin_locked_until = t + timedelta(minutes=cfg("pin.lock_minutes"))
                row.save(update_fields=["pin_failed_attempts", "pin_locked_until"])
                audit.record("auth.pin_locked", row, actor=row)
                result = "locked"
            else:
                row.pin_failed_attempts = attempts
                row.save(update_fields=["pin_failed_attempts"])
                result = f"invalid:{max_attempts - attempts}"
        else:
            if row.pin_failed_attempts > 0 or row.pin_locked_until is not None:
                row.pin_failed_attempts = 0
                row.pin_locked_until = None
                row.save(update_fields=["pin_failed_attempts", "pin_locked_until"])
            result = "ok"
    fresh = User.objects.get(pk=user.id)
    for f in ("pin_failed_attempts", "pin_locked_until", "pin_hash"):
        setattr(user, f, getattr(fresh, f))
    if result == "ok":
        return
    if result == "not_set":
        raise DomainError("pin_not_set", "أنشئ رقماً سرياً للعمليات أولاً.", 409)
    if result == "locked":
        import math
        minutes = max(1, math.ceil((user.pin_locked_until - now()).total_seconds() / 60))
        raise DomainError("pin_locked", f"أُوقف الرقم السري مؤقتاً بسبب محاولات خاطئة. حاول بعد {minutes} دقيقة أو أعد تعيينه.", 423,
                          {"locked_until": iso(user.pin_locked_until)})
    left = int(result.split(":")[1])
    raise DomainError("pin_invalid", f"الرقم السري غير صحيح. بقي لك {left} محاولات.", 422, {"attempts_left": left})


def reset_pin(user, code, pin):
    if pin_is_weak(pin):
        raise _weak()
    verify_code(user.phone, "pin_reset", code)
    with transaction.atomic():
        _store_pin(user, pin)
        user.security_hold_until = now() + timedelta(hours=cfg("security_hold_hours"))
        user.save(update_fields=["security_hold_until"])
        audit.record("auth.pin_reset", user, actor=user)


def _store_pin(user, pin):
    if pin_is_weak(pin):
        raise _weak()
    user.pin_hash = crypto.hash_password(pin)
    user.pin_set_at = now()
    user.pin_failed_attempts = 0
    user.pin_locked_until = None
    user.save(update_fields=["pin_hash", "pin_set_at", "pin_failed_attempts", "pin_locked_until"])


# ---------------------------------------------------------------- account service

def forgot_password(phone_number):
    user = User.objects.filter(phone=phone_number).first()
    if user is None or not user.is_active():
        return None
    try:
        return send_code(phone_number, "password_reset")
    except DomainError as e:
        if e.code in ("code_cooldown", "code_limit"):
            return None
        raise


def reset_password(phone_number, code, password):
    user = User.objects.filter(phone=phone_number).first()
    if user is None or not user.is_active():
        raise DomainError(*CODE_INVALID)
    verify_code(phone_number, "password_reset", code)
    with transaction.atomic():
        user.set_password(password)
        user.security_hold_until = now() + timedelta(hours=cfg("security_hold_hours"))
        user.save(update_fields=["password", "security_hold_until"])
        user.tokens().delete()
        mark_phone_verified(user)
        audit.record("auth.password_reset", user, actor=user)


def change_password(user, current, new, keep_token_id):
    if not crypto.check_password(current, user.password):
        raise ValidationFailed.one("current_password", "كلمة المرور الحالية غير صحيحة.")
    with transaction.atomic():
        user.set_password(new)
        user.save(update_fields=["password"])
        tokens = user.tokens()
        if keep_token_id:
            tokens = tokens.exclude(pk=keep_token_id)
        tokens.delete()
        audit.record("auth.password_changed", user, actor=user)


# ---------------------------------------------------------------- staff administration

ASSIGNABLE = ["support", "compliance", "finance", "admin", "super_admin"]


def rank(user):
    if user.has_role("super_admin"):
        return 3
    if user.has_role("admin"):
        return 2
    if user.has_role("support", "compliance", "finance"):
        return 1
    return 0


def role_rank(role):
    return {"super_admin": 3, "admin": 2, "support": 1, "compliance": 1, "finance": 1}.get(role, 0)


def _assert_can_manage(actor, target):
    if actor.id == target.id:
        raise DomainError("cannot_target_self", "لا يمكنك تنفيذ هذا الإجراء على حسابك.", 422)
    if not actor.has_role("super_admin") and rank(actor) <= rank(target):
        raise Forbidden()


def _assert_can_assign(actor, target, role):
    if role not in ASSIGNABLE:
        raise DomainError("role_not_assignable", "هذا الدور يُمنح تلقائياً ولا يُعدَّل يدوياً.", 422)
    _assert_can_manage(actor, target)
    if not actor.has_role("super_admin") and rank(actor) <= role_rank(role):
        raise Forbidden()


def suspend_user(actor, target, reason):
    _assert_can_manage(actor, target)
    if not target.is_active():
        raise DomainError("already_suspended", "الحساب موقوف مسبقاً.", 409)
    with transaction.atomic():
        target.suspend(reason)
        audit.record("user.suspended", target, {"reason": reason}, actor)
    return target


def unsuspend_user(actor, target):
    _assert_can_manage(actor, target)
    if target.is_active():
        raise DomainError("not_suspended", "الحساب غير موقوف.", 409)
    with transaction.atomic():
        target.unsuspend()
        audit.record("user.unsuspended", target, {}, actor)
    return target


def grant_role(actor, target, role):
    _assert_can_assign(actor, target, role)
    if target.has_role(role):
        raise DomainError("role_already_granted", "لدى المستخدم هذا الدور مسبقاً.", 409)
    with transaction.atomic():
        target.assign_role(role)
        audit.record("user.role_granted", target, {"role": role}, actor)
    return target


def revoke_role(actor, target, role):
    _assert_can_assign(actor, target, role)
    if not target.has_role(role):
        raise DomainError("role_not_granted", "ليس لدى المستخدم هذا الدور.", 409)
    with transaction.atomic():
        target.remove_role(role)
        audit.record("user.role_revoked", target, {"role": role}, actor)
    return target


# ---------------------------------------------------------------- presenters

def present_user(user, with_roles=True):
    level = int(user.kyc_level)
    data = {
        "id": user.id,
        "name": user.name,
        "phone": user.phone,
        "phone_verified": user.phone_verified_at is not None,
        "email": user.email,
        "locale": user.locale,
        "kyc": {"level": level, "label": cfg(f"kyc.levels.{level}.label_ar")},
        "pin_set": user.pin_hash is not None,
        "security_hold_until": iso(user.security_hold_until) if user.on_security_hold() else None,
    }
    if with_roles:
        data["roles"] = list(user.role_names())
    data["created_at"] = iso(user.created_at)
    return data


def present_admin_user(user):
    return {
        **present_user(user),
        "status": user.status,
        "suspended_at": iso(user.suspended_at),
        "suspension_reason": user.suspension_reason,
        "last_login_at": iso(user.last_login_at),
    }


# ---------------------------------------------------------------- input rules

CODE_DIGITS = {"code.digits": "الرمز من 6 أرقام."}
PHONE_REGEX = {"phone.regex": "رقم الموبايل السوري غير صحيح (مثال: 0912345678)."}


def _digits(request, *fields):
    data = inputs(request)
    for f in fields:
        if f in data and data[f] is not None:
            data[f] = phone.western_digits(str(data[f]).strip())


def _normalize_phone(request):
    data = inputs(request)
    if "phone" in data:
        data["phone"] = phone.normalize(data["phone"]) or data["phone"]


def _unique_phone(value, data):
    return "هذا الرقم مسجّل مسبقاً." if User.objects.filter(phone=value).exists() else None


def _unique_email(ignore_id=None):
    def check(value, data):
        qs = User.objects.filter(email=value)
        if ignore_id:
            qs = qs.exclude(pk=ignore_id)
        return "هذا البريد مسجّل مسبقاً." if qs.exists() else None
    return check


def _code_sent(message, code, status=200):
    meta = {"dev_code": code} if code is not None and exposes_codes() else None
    return ok({"message": message}, meta, status)


def _challenge_response(request, user, status):
    challenge, code, sent = start_challenge(user, request.META.get("HTTP_USER_AGENT", ""), client_ip(request._request))
    meta = {"dev_code": code} if code is not None and exposes_codes() else None
    return ok({
        "challenge_id": str(challenge.id),
        "expires_at": iso(challenge.expires_at),
        "sent_to": "•••• ••• " + user.phone[-3:],
        "code_sent": sent,
        "message": "أرسلنا رمز الدخول إلى رقمك." if sent else "أرسلنا لك رمزاً قبل قليل، وهو ما زال صالحاً.",
    }, meta, status)


# ---------------------------------------------------------------- views: auth

@endpoint("POST", auth=False, throttle="auth")
def register_view(request):
    data = inputs(request)
    _normalize_phone(request)
    data["email"] = data["email"].lower() if data.get("email") else None
    data["name"] = (data.get("name") or "").strip() if data.get("name") is not None else None
    clean = validate(data, {
        "name": "required|string|min:2|max:100",
        "phone": ["required", "string", r"regex:^\+9639\d{8}$", _unique_phone],
        "email": ["nullable", "email", "max:255", _unique_email()],
        "password": PASSWORD,
        "locale": "nullable|in:ar,en",
    }, {**PHONE_REGEX, **PASSWORD_MESSAGES})
    user = register(clean)
    return _challenge_response(request, user, 201)


@endpoint("POST", auth=False, throttle="auth")
def login_view(request):
    _normalize_phone(request)
    data = validate(inputs(request), {"phone": "required|string|max:30", "password": "required|string|max:72"})
    user = check_password(data["phone"], data["password"])
    return _challenge_response(request, user, 202)


@endpoint("POST", auth=False, throttle="auth")
def verify_view(request):
    _digits(request, "code")
    data = validate(inputs(request), {"challenge_id": "required|string|uuid", "code": "required|string|digits:6"}, CODE_DIGITS)
    user = complete_challenge(data["challenge_id"], data["code"])
    minutes = settings.TOKEN_EXPIRATION_MINUTES
    return ok({
        "user": present_user(user),
        "token": issue_token(user, (request.META.get("HTTP_USER_AGENT", "") or "")[:100] or "app"),
        "token_type": "Bearer",
        "expires_in_minutes": minutes or None,
    })


@endpoint("POST", auth=False, throttle="auth")
def forgot_password_view(request):
    _normalize_phone(request)
    data = validate(inputs(request), {"phone": ["required", "string", r"regex:^\+9639\d{8}$"]}, PHONE_REGEX)
    code = forgot_password(data["phone"])
    return _code_sent("إذا كان الرقم مسجّلاً فسيصله رمز لاستعادة كلمة المرور.", code, 202)


@endpoint("POST", auth=False, throttle="auth")
def reset_password_view(request):
    _normalize_phone(request)
    _digits(request, "code")
    data = validate(inputs(request), {
        "phone": ["required", "string", r"regex:^\+9639\d{8}$"],
        "code": "required|string|digits:6",
        "password": PASSWORD,
    }, {**PHONE_REGEX, **CODE_DIGITS, **PASSWORD_MESSAGES})
    reset_password(data["phone"], data["code"], data["password"])
    hours = cfg("security_hold_hours")
    return ok({"message": f"تم تغيير كلمة المرور. سجّل الدخول من جديد. حفاظاً على أمانك لن تتمكن من إرسال أموال خلال {hours} ساعة."})


@endpoint("GET")
def me_view(request):
    return ok(present_user(request.user))


@endpoint("PATCH")
def update_profile_view(request):
    user = request.user
    data = inputs(request)
    if "name" in data and data["name"] is not None:
        data["name"] = str(data["name"]).strip()
    if "email" in data:
        data["email"] = str(data["email"]).strip().lower() if data["email"] else None
    clean = validate(data, {
        "name": "sometimes|string|min:2|max:100",
        "email": ["sometimes", "nullable", "email", "max:255", _unique_email(user.id)],
        "locale": "sometimes|in:ar,en",
    })
    for field, value in clean.items():
        if field == "email" and value != user.email:
            user.email_verified_at = None
        setattr(user, field, value)
    user.save()
    return ok(present_user(user))


@endpoint("POST")
def logout_view(request):
    if request.user.current_token is not None:
        PersonalAccessToken.objects.filter(pk=request.user.current_token.pk).delete()
    return no_content()


@endpoint("POST")
def logout_all_view(request):
    request.user.tokens().delete()
    return no_content()


@endpoint("POST")
def change_password_view(request):
    data = validate(inputs(request), {
        "current_password": "required|string|max:72",
        "password": PASSWORD + "|different:current_password",
    }, {**PASSWORD_MESSAGES, "password.different": "اختر كلمة مرور مختلفة عن الحالية."})
    token = request.user.current_token
    change_password(request.user, data["current_password"], data["password"], token.pk if token else None)
    return ok({"message": "تم تغيير كلمة المرور، وسُجّل خروجك من باقي الأجهزة."})


PIN_RULES = "required|string|digits:6|confirmed"
PIN_MESSAGES = {
    "code.digits": "الرمز من 6 أرقام.",
    "pin.digits": "الرقم السري من 6 أرقام.",
    "pin.confirmed": "تأكيد الرقم السري غير مطابق.",
    "current_pin.digits": "الرقم السري من 6 أرقام.",
}


@endpoint("POST", throttle="pin")
def set_pin_view(request):
    _digits(request, "pin", "pin_confirmation", "current_pin")
    data = validate(inputs(request), {"pin": PIN_RULES, "current_pin": "nullable|string|digits:6"}, PIN_MESSAGES)
    set_pin(request.user, data["pin"], data.get("current_pin"))
    return ok({"message": "تم حفظ الرقم السري للعمليات."})


@endpoint("POST", throttle="pin")
def forgot_pin_view(request):
    code = send_code(request.user.phone, "pin_reset")
    return _code_sent("أرسلنا رمز إعادة تعيين الرقم السري إلى رقمك.", code)


@endpoint("POST", throttle="pin")
def reset_pin_view(request):
    _digits(request, "code", "pin", "pin_confirmation")
    data = validate(inputs(request), {"code": "required|string|digits:6", "pin": PIN_RULES}, PIN_MESSAGES)
    reset_pin(request.user, data["code"], data["pin"])
    hours = cfg("security_hold_hours")
    return ok({"message": f"تم تعيين الرقم السري. حفاظاً على أمانك لن تتمكن من إرسال أموال خلال {hours} ساعة."})


# ---------------------------------------------------------------- views: staff

@endpoint("GET", permission=USERS_VIEW)
def roles_view(request):
    out = []
    for role in Role.objects.order_by("id"):
        perms = list(role.permissionrole_set.select_related("permission").order_by("permission_id").values_list("permission__name", flat=True))
        out.append({"name": role.name, "label_ar": role.label_ar, "label_en": role.label_en, "permissions": perms})
    return ok(out)


@endpoint("GET", permission=USERS_VIEW)
def users_index_view(request):
    f = validate(inputs(request), {
        "search": "nullable|string|max:100",
        "role": "nullable|in:" + ",".join(ROLES),
        "status": "nullable|in:active,suspended",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = User.objects.all()
    if f.get("search"):
        from django.db.models import Q
        s = f["search"]
        q = Q(name__icontains=s) | Q(email__icontains=s)
        p = phone.normalize(s)
        if p:
            q |= Q(phone=p)
        qs = qs.filter(q)
    if f.get("role"):
        qs = qs.filter(id__in=RoleUser.objects.filter(role__name=f["role"]).values("user_id"))
    if f.get("status"):
        qs = qs.filter(status=f["status"])
    page = Page(qs.order_by("-id"), request, f.get("per_page") or 25)
    return paginated(page, present_admin_user)


def _target(user_id):
    return get_or_404(User, pk=int_id(user_id))


@endpoint("GET", permission=USERS_VIEW)
def user_show_view(request, user):
    return ok(present_admin_user(_target(user)))


@endpoint("POST", permission=USERS_MANAGE)
def user_suspend_view(request, user):
    target = _target(user)
    data = validate(inputs(request), {"reason": "required|string|min:3|max:500"})
    return ok(present_admin_user(suspend_user(request.user, target, data["reason"])))


@endpoint("POST", permission=USERS_MANAGE)
def user_unsuspend_view(request, user):
    return ok(present_admin_user(unsuspend_user(request.user, _target(user))))


@endpoint("POST", permission=USERS_MANAGE)
def user_grant_role_view(request, user):
    target = _target(user)
    data = validate(inputs(request), {"role": "required|in:" + ",".join(ROLES)})
    return ok(present_admin_user(grant_role(request.user, target, data["role"])))


@endpoint("DELETE", permission=USERS_MANAGE)
def user_revoke_role_view(request, user, role):
    target = _target(user)
    if role not in ROLES:
        raise NotFound()
    return ok(present_admin_user(revoke_role(request.user, target, role)))


def present_audit(log):
    actor = log.actor
    return {
        "id": log.id,
        "action": log.action,
        "actor": {"id": actor.id, "name": actor.name, "phone": actor.phone} if actor else None,
        "subject_type": log.subject_type,
        "subject_id": log.subject_id,
        "properties": log.properties if log.properties is not None else {},
        "ip_address": log.ip_address,
        "user_agent": log.user_agent,
        "created_at": iso(log.created_at),
    }


@endpoint("GET", permission=AUDIT_VIEW)
def audit_logs_view(request):
    from .shared.clock import parse_date
    f = validate(inputs(request), {
        "action": "nullable|string|max:80",
        "actor_id": "nullable|integer",
        "subject_type": "nullable|string|max:60",
        "subject_id": "nullable|integer",
        "from": "nullable|date",
        "to": "nullable|date",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = AuditLog.objects.select_related("actor")
    if f.get("action"):
        a = f["action"]
        qs = qs.filter(action__startswith=a) if a.endswith(".") else qs.filter(action=a)
    if f.get("actor_id"):
        qs = qs.filter(actor_id=int(f["actor_id"]))
    if f.get("subject_type"):
        qs = qs.filter(subject_type=f["subject_type"])
    if f.get("subject_id"):
        qs = qs.filter(subject_id=int(f["subject_id"]))
    if f.get("from"):
        qs = qs.filter(created_at__gte=parse_date(f["from"]))
    if f.get("to"):
        qs = qs.filter(created_at__lte=parse_date(f["to"]))
    page = Page(qs.order_by("-id"), request, f.get("per_page") or 50)
    return paginated(page, present_audit)
