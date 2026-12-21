"""Errors in the API's format: {"error": {"code", "message", "details"?}} (was ApiExceptionRenderer)."""
import logging

from django.conf import settings
from django.core.exceptions import ObjectDoesNotExist
from django.http import Http404
from rest_framework import exceptions as drf

from .responses import json_response

log = logging.getLogger("bank")


class DomainError(Exception):
    """A business rule refused the request: a stable code and an Arabic message."""

    def __init__(self, code, message, status=422, details=None):
        super().__init__(message)
        self.code = code
        self.message = message
        self.status = status
        self.details = details


class ValidationFailed(Exception):
    def __init__(self, errors):
        super().__init__("validation failed")
        self.errors = errors  # {field: [message, ...]}

    @classmethod
    def one(cls, field, message):
        return cls({field: [message]})


class Unauthenticated(Exception):
    pass


class Forbidden(Exception):
    pass


class NotFound(Exception):
    pass


class TooManyRequests(Exception):
    def __init__(self, retry_after):
        super().__init__("throttled")
        self.retry_after = retry_after


def render_error(exc):
    headers = {}
    if isinstance(exc, ValidationFailed):
        status, code, message, details = 422, "validation_failed", "البيانات المدخلة غير صحيحة.", exc.errors
    elif isinstance(exc, (Unauthenticated, drf.NotAuthenticated, drf.AuthenticationFailed)):
        status, code, message, details = 401, "unauthenticated", "يجب تسجيل الدخول.", None
    elif isinstance(exc, (Forbidden, drf.PermissionDenied)):
        status, code, message, details = 403, "forbidden", "ليس لديك صلاحية لهذا الإجراء.", None
    elif isinstance(exc, (NotFound, Http404, ObjectDoesNotExist, drf.NotFound)):
        status, code, message, details = 404, "not_found", "العنصر المطلوب غير موجود.", None
    elif isinstance(exc, TooManyRequests):
        status, code, message, details = 429, "too_many_requests", "طلبات كثيرة، حاول بعد قليل.", None
        headers = {"Retry-After": str(exc.retry_after), "X-RateLimit-Remaining": "0"}
    elif isinstance(exc, DomainError):
        status, code, message, details = exc.status, exc.code, exc.message, exc.details
    elif isinstance(exc, drf.MethodNotAllowed):
        status, code, details = 405, "http_error", None
        message = getattr(exc, "laravel_message", None) or "The method is not supported for this route."
    elif isinstance(exc, drf.ParseError):
        status, code, message, details = 400, "http_error", "تعذّر قراءة الطلب.", None
    elif isinstance(exc, drf.UnsupportedMediaType):
        status, code, message, details = 415, "http_error", "تعذّر تنفيذ الطلب.", None
    else:
        log.exception("Unhandled error", exc_info=exc)
        status, code, message, details = 500, "server_error", "حدث خطأ غير متوقع.", None
    body = {"code": code, "message": message}
    if details not in (None, {}, []):
        body["details"] = details
    if status == 500 and settings.DEBUG:
        body["debug"] = {"exception": type(exc).__name__, "message": str(exc)}
    return json_response({"error": body}, status, headers)


def method_not_allowed(request, allowed):
    """Laravel's MethodNotAllowedHttpException, with its exact message."""
    methods = [m.upper() for m in allowed if m.upper() not in ("OPTIONS", "HEAD")]
    if "GET" in methods:
        methods.insert(methods.index("GET") + 1, "HEAD")
    exc = drf.MethodNotAllowed(request.method)
    exc.laravel_message = (f"The {request.method} method is not supported for route {request.path.lstrip('/')}. "
                           f"Supported methods: {', '.join(methods)}.")
    return exc


def exception_handler(exc, context):
    view = context.get("view")
    if isinstance(exc, drf.MethodNotAllowed) and view is not None and not hasattr(exc, "laravel_message"):
        exc = method_not_allowed(context["request"], view.allowed_methods)
    return render_error(exc)
