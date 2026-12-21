"""The request being served, for code far from the view (audit IPs, webhook flushing)."""
import threading

_local = threading.local()


def set_request(request):
    _local.request = request


def current_request():
    return getattr(_local, "request", None)


def after_response(fn):
    """Run fn once the response is ready (Laravel's app->terminating). Outside a request, run now."""
    req = current_request()
    if req is None:
        fn()
        return
    if not hasattr(_local, "callbacks"):
        _local.callbacks = []
    _local.callbacks.append(fn)


def take_after_response():
    callbacks = getattr(_local, "callbacks", [])
    _local.callbacks = []
    return callbacks
