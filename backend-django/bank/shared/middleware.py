import logging

from .request_context import set_request, take_after_response

log = logging.getLogger("bank")


class TerminateMiddleware:
    """Keeps the current request reachable, and runs after-response work (webhook sending)."""

    def __init__(self, get_response):
        self.get_response = get_response

    def __call__(self, request):
        set_request(request)
        try:
            response = self.get_response(request)
        finally:
            set_request(None)
        callbacks = take_after_response()
        if callbacks:
            # Like Laravel's terminating(): the WSGI server calls close() once the body is sent.
            response._resource_closers.append(lambda: _run(callbacks))
        return response


def _run(callbacks):
    for fn in callbacks:
        try:
            fn()
        except Exception:  # a webhook failure never breaks the answer already given
            log.exception("after-response work failed")
