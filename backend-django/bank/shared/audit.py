"""Append-only audit log of security- and money-relevant actions (was App\\Shared\\Audit)."""
import re

from .request_context import current_request

REDACTED = "[محذوف]"
SECRET_KEYS = {"password", "password_confirmation", "current_password", "token", "code", "secret", "otp", "pin", "pin_confirmation", "current_pin"}


def subject_type(obj):
    """Laravel's Str::snake(class_basename()): LedgerAccount -> ledger_account."""
    return re.sub(r"(?<!^)(?=[A-Z])", "_", type(obj).__name__).lower()


def redact(values):
    out = {}
    for k, v in values.items():
        if isinstance(k, str) and k.lower() in SECRET_KEYS:
            out[k] = REDACTED
        elif isinstance(v, dict):
            out[k] = redact(v)
        else:
            out[k] = v
    return out


def record(action, subject=None, properties=None, actor=None):
    from ..models import AuditLog
    from .clock import now

    request = current_request()
    if actor is None and request is not None:
        actor = getattr(request, "bank_user", None)
    return AuditLog.objects.create(
        actor_id=actor.id if actor is not None else None,
        action=action,
        subject_type=subject_type(subject) if subject is not None else None,
        subject_id=subject.pk if subject is not None else None,
        properties=redact(properties) if properties else None,
        ip_address=client_ip(request) if request is not None else None,
        user_agent=(request.META.get("HTTP_USER_AGENT", "")[:255]) if request is not None else None,
        created_at=now(),
    )


def client_ip(request):
    from django.conf import settings

    if request is None:
        return None
    if settings.TRUST_PROXY:
        fwd = request.META.get("HTTP_X_FORWARDED_FOR")
        if fwd:
            return fwd.split(",")[0].strip()
    return request.META.get("REMOTE_ADDR")
