"""The bank's tables. The schema itself lives in sql/schema.sql (it has the triggers and CHECK
constraints that guard the money); these models only map it, so they are managed=False.

Timestamps behave like Laravel's: created_at/updated_at are filled on save, in app time.
"""
from django.db import models

from .shared import crypto
from .shared.clock import now


class Model(models.Model):
    """Fills created_at / updated_at like Eloquent did."""

    CREATED = True
    UPDATED = True

    class Meta:
        abstract = True
        managed = False

    def save(self, *args, **kwargs):
        t = now()
        fields = {f.attname for f in self._meta.concrete_fields}
        if self.CREATED and "created_at" in fields and self._state.adding and getattr(self, "created_at", None) is None:
            self.created_at = t
        if self.UPDATED and "updated_at" in fields:
            self.updated_at = t
            if kwargs.get("update_fields") is not None:
                kwargs["update_fields"] = list(set(kwargs["update_fields"]) | {"updated_at"})
        super().save(*args, **kwargs)

    def fresh(self):
        return type(self).objects.get(pk=self.pk)


class EncryptedText(models.TextField):
    """Laravel's `encrypted` cast: stored with Crypt::encryptString, read back in plain text."""

    def from_db_value(self, value, expression, connection):
        return None if value is None else crypto.decrypt(value)

    def get_prep_value(self, value):
        return None if value is None else crypto.encrypt(value)


# ---------------------------------------------------------------- identity

class Role(Model):
    name = models.CharField(max_length=50, unique=True)
    label_ar = models.CharField(max_length=100)
    label_en = models.CharField(max_length=100)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "roles"


class Permission(Model):
    name = models.CharField(max_length=100, unique=True)
    label_ar = models.CharField(max_length=150)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "permissions"


class PermissionRole(models.Model):
    pk = models.CompositePrimaryKey("role_id", "permission_id")
    role = models.ForeignKey(Role, models.CASCADE, db_column="role_id")
    permission = models.ForeignKey(Permission, models.CASCADE, db_column="permission_id")

    class Meta:
        managed = False
        db_table = "permission_role"


class User(Model):
    STATUS_ACTIVE = "active"
    STATUS_SUSPENDED = "suspended"

    name = models.CharField(max_length=100)
    phone = models.CharField(max_length=20, unique=True)
    phone_verified_at = models.DateTimeField(null=True)
    email = models.CharField(max_length=255, null=True)
    email_verified_at = models.DateTimeField(null=True)
    password = models.CharField(max_length=255)
    locale = models.CharField(max_length=5, default="ar")
    status = models.CharField(max_length=20, default="active")
    suspended_at = models.DateTimeField(null=True)
    suspension_reason = models.CharField(max_length=255, null=True)
    last_login_at = models.DateTimeField(null=True)
    kyc_level = models.SmallIntegerField(default=0)
    pin_hash = models.CharField(max_length=255, null=True)
    pin_set_at = models.DateTimeField(null=True)
    pin_failed_attempts = models.SmallIntegerField(default=0)
    pin_locked_until = models.DateTimeField(null=True)
    security_hold_until = models.DateTimeField(null=True)
    remember_token = models.CharField(max_length=100, null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "users"

    # DRF treats any object with is_authenticated as a user.
    is_authenticated = True
    current_token = None  # the PersonalAccessToken of this request

    def set_password(self, plain):
        self.password = crypto.hash_password(plain)

    def has_pin(self):
        return self.pin_hash is not None

    def on_security_hold(self):
        return self.security_hold_until is not None and self.security_hold_until > now()

    def is_active(self):
        return self.status == self.STATUS_ACTIVE

    def role_names(self):
        if not hasattr(self, "_roles"):
            self._roles = list(Role.objects.filter(roleuser__user_id=self.id).order_by("id").values_list("name", flat=True))
        return self._roles

    def has_role(self, *roles):
        return bool(set(self.role_names()) & set(roles))

    def has_permission(self, permission):
        if self.has_role("super_admin"):
            return True
        if not hasattr(self, "_permissions"):
            self._permissions = set(
                Permission.objects.filter(permissionrole__role__roleuser__user_id=self.id).values_list("name", flat=True)
            )
        return permission in self._permissions

    def forget_roles(self):
        for attr in ("_roles", "_permissions"):
            if hasattr(self, attr):
                delattr(self, attr)

    def assign_role(self, name):
        role = Role.objects.filter(name=name).first()
        if role is None:
            raise ValueError(f"Unknown role [{name}]. Run seed_bank.")
        RoleUser.objects.get_or_create(role_id=role.id, user_id=self.id, defaults={"created_at": now()})
        self.forget_roles()

    def remove_role(self, name):
        RoleUser.objects.filter(user_id=self.id, role__name=name).delete()
        self.forget_roles()

    @property
    def wallet(self):
        return LedgerAccount.objects.filter(owner_id=self.id, type="customer_wallet").first()

    @property
    def agent_wallet(self):
        return LedgerAccount.objects.filter(owner_id=self.id, type="agent_wallet").first()

    def tokens(self):
        return PersonalAccessToken.objects.filter(tokenable_type=PersonalAccessToken.USER_TYPE, tokenable_id=self.id)

    def suspend(self, reason=None):
        self.status = self.STATUS_SUSPENDED
        self.suspended_at = now()
        self.suspension_reason = reason
        self.save()
        self.tokens().delete()

    def unsuspend(self):
        self.status = self.STATUS_ACTIVE
        self.suspended_at = None
        self.suspension_reason = None
        self.save()


class RoleUser(models.Model):
    pk = models.CompositePrimaryKey("role_id", "user_id")
    role = models.ForeignKey(Role, models.CASCADE, db_column="role_id")
    user = models.ForeignKey(User, models.CASCADE, db_column="user_id")
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "role_user"


class PersonalAccessToken(Model):
    # Laravel's class name stays in the column so tokens issued before the move keep working.
    USER_TYPE = "App\\Modules\\Identity\\Models\\User"

    tokenable_type = models.CharField(max_length=255)
    tokenable_id = models.BigIntegerField()
    name = models.TextField()
    token = models.CharField(max_length=64, unique=True)
    abilities = models.TextField(null=True)
    last_used_at = models.DateTimeField(null=True)
    expires_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "personal_access_tokens"


class VerificationCode(Model):
    UPDATED = False
    phone = models.CharField(max_length=20)
    purpose = models.CharField(max_length=30)
    code_hash = models.CharField(max_length=64)
    attempts = models.SmallIntegerField(default=0)
    expires_at = models.DateTimeField()
    consumed_at = models.DateTimeField(null=True)
    ip_address = models.CharField(max_length=45, null=True)
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "verification_codes"


class LoginChallenge(Model):
    UPDATED = False
    id = models.UUIDField(primary_key=True)
    user = models.ForeignKey(User, models.CASCADE, db_column="user_id")
    device = models.CharField(max_length=100, null=True)
    ip_address = models.CharField(max_length=45, null=True)
    expires_at = models.DateTimeField()
    completed_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "login_challenges"


class AuditLog(Model):
    UPDATED = False
    actor = models.ForeignKey(User, models.DO_NOTHING, db_column="actor_id", null=True, related_name="+")
    action = models.CharField(max_length=80)
    subject_type = models.CharField(max_length=60, null=True)
    subject_id = models.BigIntegerField(null=True)
    properties = models.JSONField(null=True)
    ip_address = models.CharField(max_length=45, null=True)
    user_agent = models.CharField(max_length=255, null=True)
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "audit_logs"

    def save(self, *args, **kwargs):
        if not self._state.adding:
            raise RuntimeError("Audit log entries are append-only.")
        super().save(*args, **kwargs)

    def delete(self, *args, **kwargs):
        raise RuntimeError("Audit log entries are append-only.")


# ---------------------------------------------------------------- ledger

ACCOUNT_TYPE_LABELS = {"customer_wallet": "محفظة عميل", "merchant_wallet": "محفظة تاجر", "agent_wallet": "رصيد وكيل", "system": "حساب البنك"}
ACCOUNT_STATUS_LABELS = {"active": "فعّال", "frozen": "مجمّد", "closed": "مغلق"}
ENTRY_TYPE_LABELS = {
    "deposit": "إيداع", "withdrawal": "سحب", "transfer": "تحويل", "payment": "دفع",
    "refund": "استرداد", "fee": "رسوم", "adjustment": "تصحيح", "reversal": "عكس عملية",
}


class LedgerAccount(Model):
    number = models.CharField(max_length=20, unique=True)
    type = models.CharField(max_length=20)
    name_ar = models.CharField(max_length=150, null=True)
    owner = models.ForeignKey(User, models.DO_NOTHING, db_column="owner_user_id", null=True, related_name="+")
    currency = models.CharField(max_length=3)
    normal_side = models.CharField(max_length=6)
    status = models.CharField(max_length=10, default="active")
    allow_negative = models.BooleanField(default=False)
    balance_minor = models.BigIntegerField(default=0)
    frozen_at = models.DateTimeField(null=True)
    frozen_reason = models.CharField(max_length=255, null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "ledger_accounts"

    def is_active(self):
        return self.status == "active"

    def delta(self, side, amount):
        return amount if side == self.normal_side else -amount

    def formatted_number(self):
        n = self.number
        return " ".join(n[i:i + 4] for i in range(0, len(n), 4)) if n.isdigit() else n


class JournalEntry(Model):
    CREATED = False
    UPDATED = False
    reference = models.CharField(max_length=30, unique=True)
    type = models.CharField(max_length=30)
    description = models.CharField(max_length=255)
    idempotency_key = models.CharField(max_length=100, null=True, unique=True)
    request_hash = models.CharField(max_length=64, null=True)
    reverses = models.OneToOneField("self", models.DO_NOTHING, db_column="reverses_entry_id", null=True, related_name="reversed_by")
    created_by = models.ForeignKey(User, models.DO_NOTHING, db_column="created_by", null=True, related_name="+")
    metadata = models.JSONField(null=True)
    posted_at = models.DateTimeField()

    class Meta:
        managed = False
        db_table = "journal_entries"

    def lines_list(self):
        if not hasattr(self, "_lines"):
            self._lines = list(self.lines.select_related("account").order_by("id"))
        return self._lines

    def reversal(self):
        return JournalEntry.objects.filter(reverses_id=self.id).first()


class JournalLine(Model):
    UPDATED = False
    entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="entry_id", related_name="lines")
    account = models.ForeignKey(LedgerAccount, models.DO_NOTHING, db_column="account_id", related_name="lines")
    currency = models.CharField(max_length=3)
    direction = models.CharField(max_length=6)
    amount_minor = models.BigIntegerField()
    balance_after_minor = models.BigIntegerField()
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "journal_lines"


class LedgerRequest(Model):
    TYPE_LABELS = {"agent_float": "تمويل رصيد وكيل", "adjustment": "قيد تصحيح", "reversal": "عكس عملية"}
    STATUS_LABELS = {"pending": "بانتظار الاعتماد", "approved": "معتمد ومنفّذ", "rejected": "مرفوض", "failed": "تعذّر التنفيذ"}

    type = models.CharField(max_length=20)
    status = models.CharField(max_length=10, default="pending")
    payload = models.JSONField()
    amount_minor = models.BigIntegerField()
    reason = models.CharField(max_length=500)
    requested_by = models.ForeignKey(User, models.DO_NOTHING, db_column="requested_by", related_name="+")
    reviewed_by = models.ForeignKey(User, models.DO_NOTHING, db_column="reviewed_by", null=True, related_name="+")
    reviewed_at = models.DateTimeField(null=True)
    review_note = models.CharField(max_length=500, null=True)
    entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="entry_id", null=True, related_name="+")
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "ledger_requests"


# ---------------------------------------------------------------- agents, aml, kyc

class CashOutRequest(Model):
    STATUS_LABELS = {"pending": "بانتظار الاستلام من وكيل", "completed": "تم الاستلام", "cancelled": "ملغى", "expired": "انتهت صلاحيته"}

    user = models.ForeignKey(User, models.DO_NOTHING, db_column="user_id", related_name="+")
    wallet = models.ForeignKey(LedgerAccount, models.DO_NOTHING, db_column="wallet_id", related_name="+")
    amount_minor = models.BigIntegerField()
    fee_minor = models.BigIntegerField()
    code = EncryptedText()
    attempts = models.SmallIntegerField(default=0)
    status = models.CharField(max_length=12, default="pending")
    idempotency_key = models.CharField(max_length=100)
    hold_entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="hold_entry_id", related_name="+")
    settle_entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="settle_entry_id", null=True, related_name="+")
    agent_account = models.ForeignKey(LedgerAccount, models.DO_NOTHING, db_column="agent_account_id", null=True, related_name="+")
    expires_at = models.DateTimeField()
    closed_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "cash_out_requests"


class AmlAlert(Model):
    RULE_LABELS = {
        "large_transaction": "عملية كبيرة",
        "structuring": "تجزئة مبالغ قرب حد الإبلاغ",
        "velocity": "عمليات كثيرة خلال وقت قصير",
        "new_account": "مبلغ كبير لحساب جديد",
    }
    STATUS_LABELS = {"open": "مفتوح", "cleared": "لا شبهة", "escalated": "مُحال للتحقيق"}

    user = models.ForeignKey(User, models.DO_NOTHING, db_column="user_id", related_name="+")
    entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="entry_id", null=True, related_name="+")
    rule = models.CharField(max_length=30)
    severity = models.CharField(max_length=10)
    details = models.JSONField()
    status = models.CharField(max_length=10, default="open")
    reviewed_by = models.ForeignKey(User, models.DO_NOTHING, db_column="reviewed_by", null=True, related_name="+")
    reviewed_at = models.DateTimeField(null=True)
    review_note = models.CharField(max_length=500, null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "aml_alerts"


class KycSubmission(Model):
    STATUS_LABELS = {"pending": "قيد المراجعة", "approved": "مقبول", "rejected": "مرفوض"}
    ID_TYPES = {"national_id": "البطاقة الشخصية", "passport": "جواز السفر"}

    user = models.ForeignKey(User, models.DO_NOTHING, db_column="user_id", related_name="+")
    level = models.SmallIntegerField(default=2)
    status = models.CharField(max_length=10, default="pending")
    id_type = models.CharField(max_length=20)
    id_number = EncryptedText()
    id_number_hash = models.CharField(max_length=64)
    full_name = models.CharField(max_length=150)
    birth_date = models.DateField()
    reviewed_by = models.ForeignKey(User, models.DO_NOTHING, db_column="reviewed_by", null=True, related_name="+")
    reviewed_at = models.DateTimeField(null=True)
    rejection_reason = models.CharField(max_length=255, null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "kyc_submissions"

    def masked_id_number(self):
        n = str(self.id_number or "")
        return "•" * max(0, len(n) - 4) + n[-4:]


class KycDocument(Model):
    UPDATED = False
    KINDS = {"front": "وجه الوثيقة", "back": "ظهر الوثيقة", "selfie": "صورة شخصية مع الوثيقة"}

    submission = models.ForeignKey(KycSubmission, models.CASCADE, db_column="submission_id", related_name="documents")
    kind = models.CharField(max_length=10)
    path = models.CharField(max_length=255)
    mime = models.CharField(max_length=50)
    size = models.IntegerField()
    sha256 = models.CharField(max_length=64)
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "kyc_documents"


# ---------------------------------------------------------------- merchants

class Merchant(Model):
    STATUS_LABELS = {"pending": "قيد المراجعة", "active": "فعّال", "suspended": "موقوف", "rejected": "مرفوض"}

    owner = models.ForeignKey(User, models.DO_NOTHING, db_column="owner_user_id", related_name="+")
    name = models.CharField(max_length=120)
    category = models.CharField(max_length=40)
    code = models.CharField(max_length=12, unique=True)
    status = models.CharField(max_length=10, default="pending")
    fee_bp = models.SmallIntegerField()
    wallet = models.ForeignKey(LedgerAccount, models.DO_NOTHING, db_column="wallet_id", null=True, related_name="+")
    reviewed_by = models.ForeignKey(User, models.DO_NOTHING, db_column="reviewed_by", null=True, related_name="+")
    reviewed_at = models.DateTimeField(null=True)
    status_reason = models.CharField(max_length=255, null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "merchants"

    def is_active(self):
        return self.status == "active"

    def qr_payload(self):
        from .conf import cfg
        return f"{cfg('payments.link_scheme')}m/{self.code}"


class MerchantApiKey(Model):
    merchant = models.ForeignKey(Merchant, models.DO_NOTHING, db_column="merchant_id", related_name="api_keys")
    name = models.CharField(max_length=60)
    key_id = models.CharField(max_length=32, unique=True)
    secret_hash = models.CharField(max_length=64)
    webhook_url = models.CharField(max_length=255, null=True)
    webhook_secret = EncryptedText()
    last_used_at = models.DateTimeField(null=True)
    revoked_at = models.DateTimeField(null=True)
    created_by = models.ForeignKey(User, models.DO_NOTHING, db_column="created_by", related_name="+")
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "merchant_api_keys"

    @staticmethod
    def hash_secret(secret):
        return crypto.hmac(secret)


class PaymentMandate(Model):
    STATUS_LABELS = {"pending": "بانتظار موافقتك", "active": "مفعّل", "revoked": "ملغى", "expired": "منتهي الصلاحية"}

    id = models.CharField(max_length=32, primary_key=True)
    merchant = models.ForeignKey(Merchant, models.DO_NOTHING, db_column="merchant_id", related_name="+")
    api_key = models.ForeignKey(MerchantApiKey, models.DO_NOTHING, db_column="api_key_id", null=True, related_name="+")
    payer = models.ForeignKey(User, models.DO_NOTHING, db_column="payer_user_id", null=True, related_name="+")
    status = models.CharField(max_length=10, default="pending")
    max_amount_minor = models.BigIntegerField()
    currency = models.CharField(max_length=3)
    interval_days = models.SmallIntegerField()
    merchant_reference = models.CharField(max_length=100, null=True)
    description = models.CharField(max_length=140)
    idempotency_key = models.CharField(max_length=80)
    ended_by = models.CharField(max_length=10, null=True)
    expires_at = models.DateTimeField()
    approved_at = models.DateTimeField(null=True)
    last_charged_at = models.DateTimeField(null=True)
    ended_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "payment_mandates"

    def current_status(self):
        return "expired" if self.status == "pending" and self.expires_at <= now() else self.status


class PaymentIntent(Model):
    STATUS_LABELS = {"requires_payment": "بانتظار الدفع", "succeeded": "مدفوع", "cancelled": "ملغى", "expired": "منتهي الصلاحية"}

    id = models.CharField(max_length=32, primary_key=True)
    merchant = models.ForeignKey(Merchant, models.DO_NOTHING, db_column="merchant_id", related_name="+")
    api_key = models.ForeignKey(MerchantApiKey, models.DO_NOTHING, db_column="api_key_id", null=True, related_name="+")
    source = models.CharField(max_length=12)
    amount_minor = models.BigIntegerField()
    currency = models.CharField(max_length=3)
    status = models.CharField(max_length=20, default="requires_payment")
    merchant_reference = models.CharField(max_length=100, null=True)
    description = models.CharField(max_length=140, null=True)
    idempotency_key = models.CharField(max_length=100, null=True)
    payer = models.ForeignKey(User, models.DO_NOTHING, db_column="payer_user_id", null=True, related_name="+")
    entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="entry_id", null=True, related_name="+")
    fee_minor = models.BigIntegerField(default=0)
    refunded_minor = models.BigIntegerField(default=0)
    metadata = models.JSONField(null=True)
    expires_at = models.DateTimeField()
    paid_at = models.DateTimeField(null=True)
    closed_at = models.DateTimeField(null=True)
    mandate = models.ForeignKey(PaymentMandate, models.DO_NOTHING, db_column="mandate_id", null=True, related_name="+")
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "payment_intents"

    def is_payable(self):
        return self.status == "requires_payment" and self.expires_at > now()

    def qr_payload(self):
        from .conf import cfg
        return f"{cfg('payments.link_scheme')}pay/{self.id}"


class PaymentRefund(Model):
    UPDATED = False
    id = models.CharField(max_length=32, primary_key=True)
    intent = models.ForeignKey(PaymentIntent, models.DO_NOTHING, db_column="intent_id", related_name="refunds")
    amount_minor = models.BigIntegerField()
    fee_returned_minor = models.BigIntegerField()
    reason = models.CharField(max_length=255)
    idempotency_key = models.CharField(max_length=100)
    entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="entry_id", related_name="+")
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "payment_refunds"


class WebhookDelivery(Model):
    merchant = models.ForeignKey(Merchant, models.DO_NOTHING, db_column="merchant_id", related_name="+")
    api_key = models.ForeignKey(MerchantApiKey, models.DO_NOTHING, db_column="api_key_id", related_name="+")
    event = models.CharField(max_length=40)
    payload = models.JSONField()
    url = models.CharField(max_length=255)
    status = models.CharField(max_length=10, default="pending")
    attempts = models.SmallIntegerField(default=0)
    next_attempt_at = models.DateTimeField(null=True)
    last_response_code = models.SmallIntegerField(null=True)
    last_error = models.CharField(max_length=255, null=True)
    delivered_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "webhook_deliveries"


# ---------------------------------------------------------------- bills, cards

class BillPayment(Model):
    STATUS_LABELS = {"processing": "قيد التنفيذ لدى الجهة", "paid": "مدفوعة", "refunded": "لم تتم وأعيد المبلغ"}

    reference = models.CharField(max_length=30, unique=True)
    user = models.ForeignKey(User, models.DO_NOTHING, db_column="user_id", related_name="+")
    wallet = models.ForeignKey(LedgerAccount, models.DO_NOTHING, db_column="wallet_id", related_name="+")
    biller = models.CharField(max_length=40)
    account = models.CharField(max_length=40)
    customer_name = models.CharField(max_length=120, null=True)
    amount_minor = models.BigIntegerField()
    fee_minor = models.BigIntegerField(default=0)
    status = models.CharField(max_length=12)
    biller_reference = models.CharField(max_length=80, null=True)
    failure_reason = models.CharField(max_length=255, null=True)
    idempotency_key = models.CharField(max_length=100)
    entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="entry_id", related_name="+")
    refund_entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="refund_entry_id", null=True, related_name="+")
    completed_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "bill_payments"


class Card(Model):
    STATUS_LABELS = {"active": "فعّالة", "frozen": "مجمّدة", "closed": "ملغاة"}

    user = models.ForeignKey(User, models.DO_NOTHING, db_column="user_id", related_name="+")
    wallet = models.ForeignKey(LedgerAccount, models.DO_NOTHING, db_column="wallet_id", related_name="+")
    issuer_token = models.CharField(max_length=80, unique=True)
    brand = models.CharField(max_length=20)
    last4 = models.CharField(max_length=4)
    exp_month = models.SmallIntegerField()
    exp_year = models.SmallIntegerField()
    holder_name = models.CharField(max_length=60)
    status = models.CharField(max_length=10, default="active")
    daily_limit_minor = models.BigIntegerField()
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "cards"


class CardTransaction(Model):
    DECLINES = {
        "card_inactive": "البطاقة مجمّدة أو ملغاة",
        "insufficient_funds": "الرصيد غير كافٍ",
        "card_daily_limit": "تجاوز حد البطاقة اليومي",
        "limit_daily": "تجاوز الحد اليومي للحساب",
        "limit_monthly": "تجاوز الحد الشهري للحساب",
        "security_hold": "الحساب في فترة حماية بعد إعادة التعيين",
        "account_frozen": "المحفظة مجمّدة",
        "currency_not_supported": "عملة غير مدعومة",
    }

    card = models.ForeignKey(Card, models.DO_NOTHING, db_column="card_id", related_name="transactions")
    authorization_id = models.CharField(max_length=80, unique=True)
    amount_minor = models.BigIntegerField()
    merchant_name = models.CharField(max_length=120)
    merchant_category = models.CharField(max_length=10, null=True)
    status = models.CharField(max_length=10)
    decline_code = models.CharField(max_length=40, null=True)
    entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="entry_id", null=True, related_name="+")
    reversal_entry = models.ForeignKey(JournalEntry, models.DO_NOTHING, db_column="reversal_entry_id", null=True, related_name="+")
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "card_transactions"
