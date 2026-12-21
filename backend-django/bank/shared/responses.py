"""Responses in the API's format (was ApiResponse): {"data": ..., "meta"?: ...}."""
import json
import math

from django.http import HttpResponse
from rest_framework.renderers import BaseRenderer


def dumps(data):
    return json.dumps(data, ensure_ascii=False, separators=(",", ":"))


class JSONRenderer(BaseRenderer):
    media_type = "application/json"
    format = "json"
    charset = None

    def render(self, data, accepted_media_type=None, renderer_context=None):
        if data is None:
            return b""
        return dumps(data).encode("utf-8")


def json_response(payload, status=200, headers=None):
    resp = HttpResponse(dumps(payload).encode("utf-8") if payload is not None else b"{}", status=status, content_type="application/json")
    for k, v in (headers or {}).items():
        resp[k] = v
    return resp


def ok(data, meta=None, status=200):
    return json_response({"data": data, "meta": meta} if meta else {"data": data}, status)


def created(data):
    return ok(data, status=201)


def no_content():
    return HttpResponse(status=204)


class Page:
    """Laravel's LengthAwarePaginator: ?page=N, numbered from 1."""

    def __init__(self, queryset, request, per_page):
        per_page = int(per_page)
        try:
            page = int(request.query_params.get("page", 1))
        except (TypeError, ValueError):
            page = 1
        page = max(1, page)
        self.total = queryset.count()
        self.per_page = per_page
        self.page = page
        self.last_page = max(1, math.ceil(self.total / per_page))
        start = (page - 1) * per_page
        self.items = list(queryset[start:start + per_page])

    def meta(self):
        return {"page": self.page, "per_page": self.per_page, "total": self.total, "last_page": self.last_page}


def paginated(page, present):
    return ok([present(item) for item in page.items], page.meta())
