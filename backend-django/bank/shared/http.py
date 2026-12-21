"""The route middleware of the Laravel API, as one decorator.

    @endpoint("POST", auth=True, verified=True, throttle="money", idempotent=True)
    def store(request): ...

Order matches Laravel: the global api limit, sign-in, suspended accounts, confirmed phone,
permissions, the route's own limiter, then the Idempotency-Key check.
"""
import re
from functools import wraps

from django.http import QueryDict
from rest_framework.decorators import api_view, authentication_classes, permission_classes

from . import ratelimit
from .audit import client_ip
from .errors import DomainError, Forbidden, NotFound, Unauthenticated

IDEMPOTENCY_RE = re.compile(r"[A-Za-z0-9_\-:.]{8,80}")
NO_TRIM = {"password", "password_confirmation", "current_password"}


def _clean(value, key=None):
    if isinstance(value, str):
        if key not in NO_TRIM:
            value = value.strip()
        return None if value == "" else value
    if isinstance(value, list):
        return [_clean(v) for v in value]
    if isinstance(value, dict):
        return {k: _clean(v, k) for k, v in value.items()}
    return value


def inputs(request):
    """Query string and body merged, trimmed, '' as None: Laravel's $request->input()."""
    if hasattr(request, "_bank_inputs"):
        return request._bank_inputs
    data = {}
    for source in (request.query_params, request.data):
        if isinstance(source, QueryDict):
            for k in source:
                vals = source.getlist(k)
                if k.endswith("[]"):
                    data[k[:-2]] = vals
                else:
                    data[k] = vals[-1] if vals else None
        elif isinstance(source, dict):
            data.update(source)
    data = {k: _clean(v, k) for k, v in data.items() if not hasattr(v, "read")}
    request._bank_inputs = data
    return data


def files(request):
    return getattr(request, "FILES", {}) or {}


def merge(request, **values):
    inputs(request).update(values)


def western(request, *fields):
    """Arabic-Indic digits to 0-9 for fields that were sent (amounts, PINs, codes)."""
    from .phone import western_digits
    data = inputs(request)
    for f in fields:
        if f in data:
            v = western_digits(str(data[f] if data[f] is not None else "").strip())
            data[f] = None if v == "" else v


def header(request, name):
    return request.META.get("HTTP_" + name.upper().replace("-", "_"), "") or ""


LIMITS = {
    # name: [(max per minute, key function)]
    "auth": [(30, lambda r, d: "ip:" + str(client_ip(r))), (5, lambda r, d: "who:" + str(d.get("phone") or d.get("challenge_id") or ""))],
    "money": [(30, lambda r, d: "money:" + _who(r))],
    "pin": [(10, lambda r, d: "pin:" + _who(r)), (30, lambda r, d: "pin-ip:" + str(client_ip(r)))],
}


def _who(request):
    user = getattr(request, "bank_user", None)
    return str(user.id) if user is not None else str(client_ip(request))


def endpoint(*methods, auth=True, active=True, verified=False, permission=None, throttle=None, idempotent=False,
             api_limit=True, merchant_key=False):
    def decorate(view):
        @wraps(view)
        def wrapped(request, *args, **kwargs):
            raw = request._request
            user = request.user if auth or api_limit else None
            if user is not None:
                raw.bank_user = user
            if api_limit:
                ratelimit.hit("api:" + (str(user.id) if user is not None else str(client_ip(raw))), 120)
            if merchant_key:
                from ..merchants import authenticate_merchant_key
                key = authenticate_merchant_key(request)
                ratelimit.hit(f"mkey:{key.id}", 300)
            if auth:
                if user is None:
                    raise Unauthenticated()
                if active and not user.is_active():
                    raise DomainError("account_suspended", "حسابك موقوف. تواصل مع الدعم.", 403)
                if verified and user.phone_verified_at is None:
                    raise DomainError("phone_not_verified", "أكّد رقم موبايلك أولاً.", 403)
                if permission and not user.has_permission(permission):
                    raise Forbidden()
            if throttle:
                data = inputs(request)
                for limit, keyf in LIMITS[throttle]:
                    ratelimit.hit(f"{throttle}:{keyf(raw, data)}", limit)
            if idempotent is True or (idempotent and request.method in idempotent):
                key = header(raw, "Idempotency-Key")
                if not IDEMPOTENCY_RE.fullmatch(key):
                    raise DomainError("idempotency_key_required", "يلزم مفتاح العملية (Idempotency-Key) بين 8 و80 حرفاً.", 400)
            return view(request, *args, **kwargs)

        from .auth import TokenAuthentication
        wrapped = permission_classes([])(wrapped)
        wrapped = authentication_classes([TokenAuthentication] if (auth or api_limit) else [])(wrapped)
        return api_view(list(methods))(wrapped)

    return decorate


def route(**handlers):
    """One URL, several methods: route(GET=index, POST=store)."""
    views = {m.upper(): v for m, v in handlers.items()}

    def dispatch(request, *args, **kwargs):
        view = views.get(request.method)
        if view is None:
            if request.method == "OPTIONS":
                view = next(iter(views.values()))
            else:
                from .errors import method_not_allowed, render_error
                return render_error(method_not_allowed(request, list(views)))
        return view(request, *args, **kwargs)

    dispatch.csrf_exempt = True
    return dispatch


def get_or_404(model, **filters):
    qs = model.objects if isinstance(model, type) else model
    obj = qs.filter(**filters).first()
    if obj is None:
        raise NotFound()
    return obj


def int_id(value):
    """Route ids like {user}: anything not a number is simply not found."""
    if not str(value).isdigit():
        raise NotFound()
    return int(value)
