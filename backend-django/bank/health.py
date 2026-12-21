"""GET /api/v1/health: is the backend and what it depends on up? Public: up/down and timings only."""
import time

from django.conf import settings
from django.core.cache import cache
from django.db import connection
from django.http import HttpResponse

from .shared.clock import iso, now
from .shared.responses import json_response


def _redis():
    if not settings.CACHES["default"]["BACKEND"].endswith("RedisCache"):
        return True
    cache.set("health-ping", 1, 5)
    return True


def _db():
    with connection.cursor() as c:
        c.execute("select 1")


def health(request):
    results = {}
    for name, check in (("database", _db), ("redis", _redis)):
        start = time.perf_counter()
        try:
            check()
            up = True
        except Exception:  # noqa: BLE001 - reported as "down", never with details
            import logging
            logging.getLogger("bank").exception("health check %s failed", name)
            up = False
        results[name] = {"status": "up" if up else "down", "ms": round((time.perf_counter() - start) * 1000, 1)}
    healthy = all(r["status"] == "up" for r in results.values())
    return json_response({"data": {
        "status": "ok" if healthy else "degraded",
        "service": "teryaq-bank-api",
        "version": "v1",
        "time": iso(now()),
        "checks": results,
    }}, 200 if healthy else 503)


def up(request):
    return HttpResponse("<!DOCTYPE html><html><body>Application up</body></html>", content_type="text/html")
