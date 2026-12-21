"""Anti-money-laundering rules (was Modules/Aml). Raises alerts for compliance; never blocks."""
from datetime import timedelta

from django.db import connection
from django.db.models import Case, IntegerField, Value, When

from .conf import cfg
from .models import AmlAlert
from .shared import audit
from .shared.clock import iso, now
from .shared.errors import DomainError
from .shared.http import endpoint, get_or_404, inputs, int_id
from .shared.responses import Page, ok, paginated
from .shared.validation import validate


def check(user, wallet, entry, amount, direction):
    """[direction]: 'out' when money left [wallet], 'in' when it arrived. Runs inside the posting transaction."""
    c = cfg("aml")
    t = now()
    if amount >= c["large_minor"]:
        _raise(user, entry, "large_transaction", "high", {"amount_minor": amount, "direction": direction}, None)

    if wallet.created_at is not None and wallet.created_at > t - timedelta(days=c["new_account_days"]) and amount >= c["new_account_minor"]:
        _raise(user, entry, "new_account", "medium", {
            "amount_minor": amount, "direction": direction, "account_opened_at": iso(wallet.created_at),
        }, t - timedelta(days=1))

    if direction != "out":
        return

    floor = c["large_minor"] * c["structuring_floor_bp"] // 10_000
    near = [a for a in _outgoing(wallet, t - timedelta(days=1)) if floor <= a < c["large_minor"]]
    if len(near) >= c["structuring_count"]:
        _raise(user, entry, "structuring", "high", {"count_24h": len(near), "total_minor": sum(near), "floor_minor": floor},
               t - timedelta(days=1))

    last_hour = _outgoing(wallet, t - timedelta(hours=1))
    if len(last_hour) >= c["velocity_count"]:
        _raise(user, entry, "velocity", "medium", {"count_1h": len(last_hour), "total_minor": sum(last_hour)},
               t - timedelta(hours=1))


def _outgoing(wallet, since):
    with connection.cursor() as cur:
        cur.execute("""
            SELECT l.amount_minor FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
            WHERE l.account_id = %s AND l.direction = 'debit' AND e.type <> 'reversal' AND e.posted_at >= %s""",
                    [wallet.id, since])
        return [int(r[0]) for r in cur.fetchall()]


def _raise(user, entry, rule, severity, details, dedupe_since):
    if dedupe_since is not None and AmlAlert.objects.filter(user_id=user.id, rule=rule, created_at__gte=dedupe_since).exists():
        return
    AmlAlert.objects.create(user_id=user.id, entry_id=entry.id, rule=rule, severity=severity,
                            details={**details, "reference": entry.reference}, status="open")


def present(a):
    u = a.user
    return {
        "id": a.id,
        "rule": a.rule,
        "rule_label": AmlAlert.RULE_LABELS.get(a.rule, a.rule),
        "severity": a.severity,
        "status": a.status,
        "status_label": AmlAlert.STATUS_LABELS[a.status],
        "user": {"id": u.id, "name": u.name, "phone": u.phone},
        "details": a.details,
        "review_note": a.review_note,
        "reviewed_by": a.reviewed_by.name if a.reviewed_by_id else None,
        "created_at": iso(a.created_at),
    }


@endpoint("GET", permission="aml.review")
def alerts_view(request):
    f = validate(inputs(request), {
        "status": "nullable|in:open,cleared,escalated",
        "rule": "nullable|in:" + ",".join(AmlAlert.RULE_LABELS),
        "user_id": "nullable|integer",
    })
    qs = AmlAlert.objects.filter(status=f.get("status") or "open").select_related("user", "reviewed_by")
    if f.get("rule"):
        qs = qs.filter(rule=f["rule"])
    if f.get("user_id"):
        qs = qs.filter(user_id=int(f["user_id"]))
    qs = qs.annotate(_sev=Case(When(severity="high", then=Value(0)), When(severity="medium", then=Value(1)),
                               default=Value(2), output_field=IntegerField())).order_by("_sev", "id")
    return paginated(Page(qs, request, 25), present)


@endpoint("POST", permission="aml.review")
def resolve_view(request, alert):
    a = get_or_404(AmlAlert.objects.select_related("user"), pk=int_id(alert))
    data = validate(inputs(request), {
        "resolution": "required|in:cleared,escalated",
        "note": "required|string|min:5|max:500",
    })
    if a.status != "open":
        raise DomainError("alert_closed", "تمت مراجعة هذا التنبيه مسبقاً.", 409)
    a.status, a.reviewed_by_id, a.reviewed_at, a.review_note = data["resolution"], request.user.id, now(), data["note"]
    a.save()
    audit.record("aml.alert_" + data["resolution"], a, {"rule": a.rule})
    a = AmlAlert.objects.select_related("user", "reviewed_by").get(pk=a.pk)
    return ok(present(a))
