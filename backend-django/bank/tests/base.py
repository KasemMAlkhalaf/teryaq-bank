"""The Laravel suite's TestCase, in Django: a seeded bank, users, tokens, JSON calls.

Tests run on a *_test database (Django creates and drops it). Webhook HTTP calls are
recorded, never sent (Laravel's Http::fake): see self.webhook_calls.
"""
import json
import random
import uuid
from unittest import mock

from django.core.cache import cache
from django.db import DatabaseError, connection, transaction
from django.test import TestCase
from rest_framework.test import APIClient

from bank import conf, seed, webhooks
from bank.ledger import credit, debit, open_wallet, post, system
from bank.models import User
from bank.shared import crypto, sms
from bank.shared.auth import issue_token
from bank.shared.clock import now, travel_back

_PASSWORD_HASH = None


class Resp:
    """A response with Laravel-style assertions."""

    def __init__(self, test, r):
        self.t, self.r = test, r
        self.status = r.status_code
        self.content = b"".join(r.streaming_content) if getattr(r, "streaming", False) else r.content
        self.headers = r

    def json(self, path=None):
        data = json.loads(self.content.decode() or "null")
        if path is None:
            return data
        for part in path.split("."):
            if data is None:
                return None
            data = data[int(part)] if isinstance(data, list) else data.get(part)
        return data

    def assert_status(self, status):
        self.t.assertEqual(self.status, status, self.content.decode(errors="replace")[:800])
        return self

    def ok(self):
        return self.assert_status(200)

    def created(self):
        return self.assert_status(201)

    def forbidden(self):
        return self.assert_status(403)

    def unauthorized(self):
        return self.assert_status(401)

    def not_found(self):
        return self.assert_status(404)

    def path(self, path, value):
        self.t.assertEqual(self.json(path), value, self.content.decode()[:800])
        return self

    def count(self, n, path="data"):
        self.t.assertEqual(len(self.json(path)), n, self.content.decode()[:800])
        return self

    def error(self, status, code):
        self.assert_status(status)
        return self.path("error.code", code)

    def invalid(self, *fields):
        self.assert_status(422)
        self.t.assertEqual(self.json("error.code"), "validation_failed", self.content.decode()[:800])
        for f in fields:
            self.t.assertIn(f, self.json("error.details"), self.content.decode()[:800])
        return self


class BankTestCase(TestCase):
    @classmethod
    def setUpTestData(cls):
        seed.essentials()

    def setUp(self):
        cache.clear()
        travel_back()
        sms.sender().messages.clear()
        self.webhook_calls = []
        self.webhook_status = 200

        def fake_post(url, body, headers, timeout):
            self.webhook_calls.append({"url": url, "body": body, "headers": headers})
            if isinstance(self.webhook_status, Exception):
                raise self.webhook_status
            return self.webhook_status

        p = mock.patch.object(webhooks, "http_post", side_effect=fake_post)
        p.start()
        self.addCleanup(p.stop)
        # phpunit.xml's forced env
        self.set_cfg("cards.webhook_secret", "test_card_secret")
        self.set_cfg("webhooks.allow_http", False)

    def set_cfg(self, path, value):
        """Laravel's config([...]) for one test."""
        *parents, last = path.split(".")
        node = conf.BANK
        for part in parents:
            node = node[int(part)] if part.isdigit() and int(part) in node else node[part]
        missing = object()
        old = node.get(last, missing)
        node[last] = value
        self.addCleanup(lambda: node.pop(last) if old is missing else node.__setitem__(last, old))

    def tearDown(self):
        travel_back()

    # ---------------------------------------------------------------- users

    def make_user(self, **attrs):
        global _PASSWORD_HASH
        if _PASSWORD_HASH is None:
            _PASSWORD_HASH = crypto.hash_password("password")
        while True:
            phone = "+963999" + f"{random.randint(0, 999_999):06d}"
            if not User.objects.filter(phone=phone).exists():
                break
        password = attrs.pop("password", None)
        values = dict(name="مستخدم اختبار", phone=phone, phone_verified_at=now(), email=None,
                      password=_PASSWORD_HASH, status="active", kyc_level=0, locale="ar")
        values.update(attrs)
        u = User(**values)
        if password is not None:
            u.set_password(password)
        u.save()
        return u

    def user_with_role(self, role, **attrs):
        u = self.make_user(**attrs)
        u.assign_role(role)
        return u

    def customer_with_wallet(self, balance=0, **attrs):
        attrs.setdefault("kyc_level", 1)
        u = self.user_with_role("customer", **attrs)
        w = open_wallet(u)
        if balance > 0:
            self.deposit(w, balance)
        return User.objects.get(pk=u.pk)

    def deposit(self, wallet, amount, key=None):
        return post("deposit", "إيداع اختبار", [debit(self.system("SYS-SETTLEMENT"), amount), credit(wallet, amount)], key)

    def with_pin(self, user, pin="246810"):
        user.pin_hash = crypto.hash_password(pin)
        user.pin_set_at = now()
        user.save()
        return user

    def system(self, number):
        return system(number)

    def as_user(self, user):
        return {"Authorization": "Bearer " + issue_token(user, "test")}

    def money_headers(self, user, key=None):
        return {**self.as_user(user), "Idempotency-Key": key or str(uuid.uuid4())}

    def sms(self):
        return sms.sender()

    def sign_in(self, user, password="password"):
        challenge = self.post("auth/login", {"phone": user.phone, "password": password}).assert_status(202).json("data.challenge_id")
        token = self.post("auth/login/verify", {"challenge_id": challenge, "code": self.sms().last_code_for(user.phone)}).ok().json("data.token")
        return {"Authorization": f"Bearer {token}"}

    def assert_db_rejects(self, fn):
        try:
            with transaction.atomic():
                fn()
        except (DatabaseError, RuntimeError):
            return
        self.fail("The database accepted a write it should have refused.")

    def sql(self, query, params=None):
        with connection.cursor() as c:
            c.execute(query, params or [])
            if c.description is None:
                return None
            return c.fetchall()

    # ---------------------------------------------------------------- requests

    def call(self, method, url, data=None, headers=None, files=None):
        client = APIClient()
        extra = {"HTTP_" + k.upper().replace("-", "_"): v for k, v in (headers or {}).items()}
        url = "/api/v1/" + url.lstrip("/")
        fn = getattr(client, method.lower())
        if method.upper() == "GET":
            r = fn(url, data or {}, **extra)
        elif files is not None:
            r = fn(url, {**(data or {}), **files}, format="multipart", **extra)
        else:
            r = fn(url, json.dumps(data if data is not None else {}), content_type="application/json", **extra)
        return Resp(self, r)

    def get(self, url, headers=None, data=None):
        return self.call("GET", url, data, headers)

    def post(self, url, data=None, headers=None, files=None):
        return self.call("POST", url, data, headers, files)

    def patch(self, url, data=None, headers=None):
        return self.call("PATCH", url, data, headers)

    def delete(self, url, data=None, headers=None):
        return self.call("DELETE", url, data, headers)
