"""Identity review for KYC level 2 (was Modules/Kyc).

Files are checked by content, stored privately under random names, never given a URL, and
streamed only to staff with kyc.review, each view audited. The ID number is encrypted; an
HMAC of it lets one identity back at most one approved account.
"""
import hashlib
import re
import secrets
import string
from datetime import date

from django.conf import settings
from django.db import transaction
from django.http import FileResponse

from .conf import cfg
from .models import KycDocument, KycSubmission, User
from .shared import audit, crypto, phone, sniff
from .shared.clock import iso, now, parse_date
from .shared.errors import DomainError, NotFound, ValidationFailed
from .shared.http import endpoint, files, get_or_404, inputs, int_id
from .shared.responses import Page, created, ok, paginated
from .shared.validation import validate


def identity_hash(id_type, number):
    return crypto.hmac(id_type + "|" + re.sub(r"\s+", "", number))


def _path(rel):
    return settings.KYC_STORAGE / rel


def submit(user, data, uploads):
    if int(user.kyc_level) < 1:
        raise DomainError("kyc_level_1_required", "أكّد رقم موبايلك أولاً.", 403)
    if int(user.kyc_level) >= 2:
        raise DomainError("already_verified", "هويتك موثّقة مسبقاً.", 409)
    if KycSubmission.objects.filter(user_id=user.id, status="pending").exists():
        raise DomainError("kyc_pending", "لديك طلب توثيق قيد المراجعة.", 409)

    allowed = {**sniff.IMAGES, "application/pdf": "pdf"}
    checked = {}
    for kind, f in uploads.items():
        mime = sniff.of_upload(f)
        if mime not in allowed:
            raise ValidationFailed.one(kind, "الملف يجب أن يكون صورة (JPG أو PNG أو WEBP) أو PDF.")
        checked[kind] = (f, mime, allowed[mime])

    stored = []
    try:
        with transaction.atomic():
            sub = KycSubmission.objects.create(
                user_id=user.id, level=2, status="pending", id_type=data["id_type"], id_number=data["id_number"],
                id_number_hash=identity_hash(data["id_type"], data["id_number"]), full_name=data["full_name"],
                birth_date=parse_date(data["birth_date"]).date(),
            )
            for kind, (f, mime, ext) in checked.items():
                name = "".join(secrets.choice(string.ascii_letters + string.digits) for _ in range(32))
                rel = f"kyc/{user.id}/{sub.id}/{name}.{ext}"
                f.seek(0)
                content = f.read()
                target = _path(rel)
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(content)
                stored.append(target)
                KycDocument.objects.create(submission_id=sub.id, kind=kind, path=rel, mime=mime, size=len(content),
                                           sha256=hashlib.sha256(content).hexdigest())
            audit.record("kyc.submitted", sub, {"id_type": data["id_type"]}, user)
            return sub
    except Exception:
        for p in stored:
            p.unlink(missing_ok=True)  # no orphan files when the database refused
        raise


def approve(actor, sub):
    _assert_pending(sub)
    if KycSubmission.objects.filter(id_number_hash=sub.id_number_hash, status="approved").exists():
        raise DomainError("identity_in_use", "هذه الوثيقة موثّقة على حساب آخر.", 409)
    with transaction.atomic():
        sub.status, sub.reviewed_by_id, sub.reviewed_at = "approved", actor.id, now()
        sub.save()
        user = User.objects.get(pk=sub.user_id)
        user.kyc_level = max(2, int(user.kyc_level))
        user.save()
        audit.record("kyc.approved", sub, {"user_id": user.id, "level": 2}, actor)
        return sub


def reject(actor, sub, reason):
    _assert_pending(sub)
    sub.status, sub.reviewed_by_id, sub.reviewed_at, sub.rejection_reason = "rejected", actor.id, now(), reason
    sub.save()
    audit.record("kyc.rejected", sub, {"reason": reason}, actor)
    return sub


def _assert_pending(sub):
    if sub.status != "pending":
        raise DomainError("kyc_closed", "تمت مراجعة هذا الطلب مسبقاً.", 409)


# ---------------------------------------------------------------- views: customer

@endpoint("GET", "POST", verified=True, throttle=None)
def kyc_view(request):
    return _show(request) if request.method == "GET" else _store(request)


def _show(request):
    user = request.user
    last = KycSubmission.objects.filter(user_id=user.id).order_by("-id").first()
    level = int(user.kyc_level)
    return ok({
        "level": level,
        "label": cfg(f"kyc.levels.{level}.label_ar"),
        "next_level_limits": cfg(f"kyc.levels.{min(3, level + 1)}"),
        "submission": {
            "id": last.id,
            "status": last.status,
            "status_label": KycSubmission.STATUS_LABELS[last.status],
            "id_type": last.id_type,
            "rejection_reason": last.rejection_reason,
            "submitted_at": iso(last.created_at),
        } if last else None,
    })


def _adult(value, data):
    d = parse_date(value)
    if d is None:
        return None
    t = now()
    try:
        limit = t.replace(year=t.year - 18)
    except ValueError:  # 29 February
        limit = t.replace(year=t.year - 18, day=28)
    if not d < limit:
        return "يجب أن يكون عمرك 18 سنة على الأقل."
    if not d > parse_date("1900-01-01"):
        return "The birth date field must be a date after 1900-01-01."
    return None


def _store(request):
    from .shared import ratelimit
    from .shared.http import LIMITS
    # throttle:pin applies to this POST only.
    for limit, keyf in LIMITS["pin"]:
        ratelimit.hit(f"pin:{keyf(request._request, {})}", limit)

    data = dict(inputs(request))
    data["id_number"] = phone.western_digits(str(data.get("id_number") or "").strip()) or None
    up = files(request)
    for k in ("front", "back", "selfie"):
        if k in up:
            data[k] = up[k]
    max_kb = int(cfg("kyc_documents.max_kb"))
    clean = validate(data, {
        "id_type": "required|in:" + ",".join(KycSubmission.ID_TYPES),
        "id_number": ["required", "string", "regex:/^[A-Za-z0-9]{6,20}$/"],
        "full_name": "required|string|min:5|max:150",
        "birth_date": ["required", "date", _adult],
        "front": f"required|file|max:{max_kb}",
        "back": f"required_if:id_type,national_id|nullable|file|max:{max_kb}",
        "selfie": f"required|file|max:{max_kb}",
    }, {
        "id_number.regex": "رقم الوثيقة غير صحيح.",
        "back.required_if": "أرفق صورة ظهر البطاقة الشخصية.",
    })
    uploads = {k: up[k] for k in ("front", "back", "selfie") if up.get(k) is not None}
    sub = submit(request.user, clean, uploads)
    return created({
        "id": sub.id,
        "status": sub.status,
        "status_label": KycSubmission.STATUS_LABELS[sub.status],
        "message": "استلمنا وثائقك. سنراجعها ونبلغك بالنتيجة.",
    })


# ---------------------------------------------------------------- views: staff

def present(s, detail):
    u = s.user
    return {
        "id": s.id,
        "status": s.status,
        "status_label": KycSubmission.STATUS_LABELS[s.status],
        "user": {"id": u.id, "name": u.name, "phone": u.phone, "kyc_level": int(u.kyc_level)},
        "id_type": s.id_type,
        "id_type_label": KycSubmission.ID_TYPES[s.id_type],
        "id_number": s.id_number if detail else s.masked_id_number(),
        "full_name": s.full_name,
        "birth_date": s.birth_date.isoformat() if isinstance(s.birth_date, date) else str(s.birth_date),
        "rejection_reason": s.rejection_reason,
        "reviewed_by": s.reviewed_by.name if s.reviewed_by_id else None,
        "reviewed_at": iso(s.reviewed_at),
        "submitted_at": iso(s.created_at),
        "documents": [{
            "id": d.id, "kind": d.kind, "kind_label": KycDocument.KINDS[d.kind], "mime": d.mime, "size": d.size,
        } for d in s.documents.order_by("id")] if detail else None,
    }


def _submission(sid):
    return get_or_404(KycSubmission.objects.select_related("user", "reviewed_by"), pk=int_id(sid))


REVIEW = dict(permission="kyc.review")


@endpoint("GET", **REVIEW)
def admin_index_view(request):
    f = validate(inputs(request), {"status": "nullable|in:pending,approved,rejected", "user_id": "nullable|integer"})
    qs = KycSubmission.objects.select_related("user", "reviewed_by")
    if f.get("user_id"):
        # One customer's history (any status), newest first.
        qs = qs.filter(user_id=int(f["user_id"]))
        if f.get("status"):
            qs = qs.filter(status=f["status"])
        qs = qs.order_by("-id")
    else:
        # A status queue, worked oldest first.
        qs = qs.filter(status=f.get("status") or "pending").order_by("id")
    return paginated(Page(qs, request, 25), lambda s: present(s, False))


@endpoint("GET", **REVIEW)
def admin_show_view(request, submission):
    s = _submission(submission)
    # The full ID number is personal data: who opened it is recorded.
    audit.record("kyc.submission_viewed", s)
    return ok(present(s, True))


@endpoint("GET", **REVIEW)
def admin_document_view(request, submission, document):
    s = _submission(submission)
    d = get_or_404(KycDocument, pk=int_id(document))
    if d.submission_id != s.id:
        raise NotFound()
    audit.record("kyc.document_viewed", s, {"document": d.kind}, request.user)
    target = _path(d.path)
    if not target.is_file():
        raise NotFound()
    ext = d.path.rsplit(".", 1)[-1]
    resp = FileResponse(open(target, "rb"), content_type=d.mime, filename=f"{d.kind}.{ext}")
    resp["Content-Disposition"] = f'inline; filename={d.kind}.{ext}'
    resp["Cache-Control"] = "no-store, private"
    resp["X-Content-Type-Options"] = "nosniff"
    return resp


@endpoint("POST", **REVIEW)
def admin_approve_view(request, submission):
    s = approve(request.user, _submission(submission))
    return ok(present(KycSubmission.objects.select_related("user", "reviewed_by").get(pk=s.pk), False))


@endpoint("POST", **REVIEW)
def admin_reject_view(request, submission):
    s = _submission(submission)
    reason = validate(inputs(request), {"reason": "required|string|min:5|max:255"})["reason"]
    s = reject(request.user, s, reason)
    return ok(present(KycSubmission.objects.select_related("user", "reviewed_by").get(pk=s.pk), False))
