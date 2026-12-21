from django.urls import include, path

from bank import health

urlpatterns = [
    path("up", health.up),
    path("api/v1/", include("bank.urls")),
]


def handler404(request, exception=None):
    from bank.shared.errors import NotFound, render_error
    return render_error(NotFound())


def handler500(request):
    from bank.shared.errors import render_error
    return render_error(RuntimeError("server error"))
