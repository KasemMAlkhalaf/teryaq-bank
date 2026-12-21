"""Bearer tokens in Laravel Sanctum's format, so tokens issued before the move stay valid.

The client sends "id|secret"; the table keeps sha256(secret). Tokens expire after
SANCTUM_TOKEN_EXPIRATION minutes (from created_at) or at expires_at.
"""
from datetime import timedelta

from django.conf import settings
from rest_framework.authentication import BaseAuthentication

from . import crypto
from .clock import now


def bearer(request):
    header = request.META.get("HTTP_AUTHORIZATION", "")
    if header[:7].lower() == "bearer ":
        return header[7:].strip()
    return None


def user_for_token(plain):
    from ..models import PersonalAccessToken, User

    if not plain:
        return None, None
    if "|" in plain:
        token_id, secret = plain.split("|", 1)
        if not token_id.isdigit():
            return None, None
        row = PersonalAccessToken.objects.filter(pk=int(token_id)).first()
        if row is None or not crypto.equals(row.token, crypto.sha256(secret)):
            return None, None
    else:
        row = PersonalAccessToken.objects.filter(token=crypto.sha256(plain)).first()
        if row is None:
            return None, None
    t = now()
    minutes = settings.TOKEN_EXPIRATION_MINUTES
    if minutes and row.created_at is not None and row.created_at <= t - timedelta(minutes=minutes):
        return None, None
    if row.expires_at is not None and row.expires_at <= t:
        return None, None
    if row.tokenable_type != PersonalAccessToken.USER_TYPE:
        return None, None
    user = User.objects.filter(pk=row.tokenable_id).first()
    if user is None:
        return None, None
    PersonalAccessToken.objects.filter(pk=row.pk).update(last_used_at=t)
    user.current_token = row
    return user, row


def issue_token(user, name):
    from ..models import PersonalAccessToken

    secret = crypto.new_token_secret()
    minutes = settings.TOKEN_EXPIRATION_MINUTES
    t = now()
    row = PersonalAccessToken.objects.create(
        tokenable_type=PersonalAccessToken.USER_TYPE,
        tokenable_id=user.id,
        name=name,
        token=crypto.sha256(secret),
        abilities='["*"]',
        expires_at=t + timedelta(minutes=minutes) if minutes > 0 else None,
    )
    return f"{row.id}|{secret}"


class TokenAuthentication(BaseAuthentication):
    def authenticate(self, request):
        user, token = user_for_token(bearer(request))
        if user is None:
            return None
        request._request.bank_user = user
        return user, token

    def authenticate_header(self, request):
        return "Bearer"
