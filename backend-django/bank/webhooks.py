"""Event notifications to merchants (was Merchants/Services/Webhooks, ADR-9).

Rows are written in the same transaction as the event; they are sent right after the
response, then retried by `webhooks_deliver` after 1m, 5m, 30m, 2h, 6h and 24h.
Signature: `Teryaq-Signature: t={unix},v1={hex}`, hex = HMAC-SHA256(secret, "{t}.{body}").
"""
import json
import time
from datetime import timedelta

import requests
from django.db import transaction

from .conf import cfg
from .models import MerchantApiKey, WebhookDelivery
from .shared import crypto
from .shared.clock import iso, now
from .shared.request_context import after_response, current_request

def http_post(url, body, headers, timeout):
    """One HTTP POST; returns the status code. Tests replace this."""
    return requests.post(url, data=body.encode("utf-8"), headers=headers, timeout=timeout).status_code


def emit(merchant, key_id, event, data):
    """[key_id]: the API key that created the object; otherwise every active key with a webhook URL."""
    keys = MerchantApiKey.objects.filter(merchant_id=merchant.id, revoked_at__isnull=True, webhook_url__isnull=False)
    if key_id:
        keys = keys.filter(pk=key_id)
    for key in keys.order_by("id"):
        d = WebhookDelivery.objects.create(
            merchant_id=merchant.id, api_key_id=key.id, event=event,
            payload={"type": event, "created_at": iso(now()), "data": data},
            url=key.webhook_url, status="pending", next_attempt_at=now(),
        )
        _queue(d.id)


def _queue(delivery_id):
    """Send after the response (in a request) or after commit (commands); retried later if that fails."""
    req = current_request()
    if req is not None:
        pending = getattr(req, "_bank_webhooks", None)
        if pending is None:
            pending = req._bank_webhooks = []
            after_response(lambda: send_now(pending))
        pending.append(delivery_id)
    else:
        if not _outside:
            transaction.on_commit(flush)
        _outside.append(delivery_id)


_outside = []  # queued outside a request (commands, tests): sent on commit or by flush()


def flush():
    """Send what was queued outside a request now (Laravel's Webhooks::flush)."""
    ids = list(_outside)
    _outside.clear()
    send_now(ids)


def send_now(ids):
    if not ids:
        return
    for d in WebhookDelivery.objects.filter(id__in=list(ids), status="pending").select_related("api_key").order_by("id"):
        deliver(d)


def deliver_due(limit=100):
    due = list(WebhookDelivery.objects.filter(status="pending", next_attempt_at__lte=now())
               .select_related("api_key").order_by("id")[:limit])
    for d in due:
        deliver(d)
    return len(due)


def deliver(d):
    key = d.api_key
    body = json.dumps({"id": f"evt_{d.id}", **d.payload}, ensure_ascii=False, separators=(",", ":"))
    t = int(time.time())
    code, error = None, None
    try:
        code = http_post(d.url, body, {
            "Teryaq-Event": d.event,
            "Teryaq-Delivery": f"evt_{d.id}",
            "Teryaq-Signature": signature(str(key.webhook_secret or ""), t, body),
            "User-Agent": "TeryaqBank-Webhooks/1",
            "Content-Type": "application/json",
        }, int(cfg("webhooks.timeout_seconds")))
        if 200 <= code < 300:
            d.status, d.attempts, d.last_response_code = "delivered", d.attempts + 1, code
            d.last_error, d.delivered_at, d.next_attempt_at = None, now(), None
            d.save()
            return
        error = f"HTTP {code}"
    except Exception as e:  # noqa: BLE001 - any failure is retried later
        error = str(e)[:255]

    attempts = d.attempts + 1
    schedule = cfg("webhooks.retry_minutes")
    give_up = attempts > len(schedule)
    d.status = "failed" if give_up else "pending"
    d.attempts, d.last_response_code, d.last_error = attempts, code, error
    d.next_attempt_at = None if give_up else now() + timedelta(minutes=schedule[attempts - 1])
    d.save()


def signature(secret, timestamp, body):
    return f"t={timestamp},v1={crypto.hmac_with(secret, f'{timestamp}.{body}')}"
