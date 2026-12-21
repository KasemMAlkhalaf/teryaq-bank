import json

from django.test import override_settings

from bank import identity
from bank.models import AuditLog, User
from bank.shared.clock import travel
from bank.shared.errors import DomainError
from bank.tests.base import BankTestCase


class AuthTest(BankTestCase):
    def test_register_sends_a_code_and_the_first_sign_in_confirms_the_number_and_opens_a_wallet(self):
        r = self.post("auth/register", {"name": "سارة", "phone": "٠٩٣٣ ١٢٣ ٤٥٦", "password": "secret123"})
        r.created().path("data.sent_to", "•••• ••• 456").path("data.code_sent", True)
        self.assertNotIn("token", r.json("data"))
        user = User.objects.get(phone="+963933123456")
        self.assertEqual(user.kyc_level, 0)
        self.assertIsNone(user.wallet)
        code = self.sms().last_code_for("+963933123456")
        self.assertEqual(r.json("meta.dev_code"), code)
        v = self.post("auth/login/verify", {"challenge_id": r.json("data.challenge_id"), "code": code}).ok()
        v.path("data.user.roles", ["customer"]).path("data.user.phone_verified", True).path("data.user.kyc.level", 1).path("data.user.pin_set", False)
        self.assertNotIn("password", v.json("data.user"))
        self.get("wallet", {"Authorization": "Bearer " + v.json("data.token")}).ok().path("data.balance_minor", 0).path("data.kyc.level", 1)
        self.assertEqual(list(AuditLog.objects.order_by("id").values_list("action", flat=True)),
                         ["auth.phone_verified", "account.opened", "auth.login"])

    def test_register_errors_use_the_standard_shape(self):
        self.make_user(phone="+963933123456")
        r = self.post("auth/register", {"name": "x", "phone": "0933123456", "password": "short"}).invalid("name", "phone", "password")
        r.path("error.details.phone.0", "هذا الرقم مسجّل مسبقاً.")

    def test_the_password_alone_never_gives_a_token(self):
        user = self.make_user(phone="+963933123456", password="secret123")
        r = self.post("auth/login", {"phone": "+963 933 123 456", "password": "secret123"}).assert_status(202)
        self.assertNotIn("token", r.json("data"))
        for k in ("challenge_id", "expires_at", "sent_to"):
            self.assertIn(k, r.json("data"))
        self.assertEqual(user.tokens().count(), 0)
        self.assertIn("رمز الدخول إلى ترياق بنك", self.sms().messages[0]["message"])

    def test_login_gives_one_answer_for_unknown_number_and_wrong_password(self):
        self.make_user(phone="+963933123456", password="secret123")
        wrong = self.post("auth/login", {"phone": "0933123456", "password": "nope12345"})
        unknown = self.post("auth/login", {"phone": "0944000000", "password": "nope12345"})
        wrong.error(401, "invalid_credentials")
        self.assertEqual(wrong.json(), unknown.json())
        self.assertEqual(self.sms().messages, [])

    def test_a_challenge_needs_its_own_users_code_and_works_once(self):
        sara = self.make_user(phone="+963933123456", password="secret123")
        omar = self.make_user(phone="+963944123456", password="secret123")
        ch = self.post("auth/login", {"phone": sara.phone, "password": "secret123"}).json("data.challenge_id")
        self.post("auth/login", {"phone": omar.phone, "password": "secret123"})
        self.post("auth/login/verify", {"challenge_id": ch, "code": self.sms().last_code_for(omar.phone)}).error(422, "code_invalid")
        code = self.sms().last_code_for(sara.phone)
        self.post("auth/login/verify", {"challenge_id": ch, "code": code}).ok()
        self.post("auth/login/verify", {"challenge_id": ch, "code": code}).error(422, "code_invalid")
        self.post("auth/login/verify", {"challenge_id": "0b0f4d5e-8a52-4a51-9a59-1c7e2b2b0d11", "code": "123456"}).error(422, "code_invalid")

    def test_challenges_expire(self):
        user = self.make_user(password="secret123")
        ch = self.post("auth/login", {"phone": user.phone, "password": "secret123"}).json("data.challenge_id")
        code = self.sms().last_code_for(user.phone)
        travel(6 * 60)
        self.post("auth/login/verify", {"challenge_id": ch, "code": code}).error(422, "code_invalid")

    def test_signing_in_again_within_a_minute_reuses_the_code_already_sent(self):
        user = self.make_user(password="secret123")
        self.post("auth/login", {"phone": user.phone, "password": "secret123"}).assert_status(202)
        code = self.sms().last_code_for(user.phone)
        second = self.post("auth/login", {"phone": user.phone, "password": "secret123"}).assert_status(202).path("data.code_sent", False)
        self.assertEqual(len(self.sms().messages), 1)
        self.post("auth/login/verify", {"challenge_id": second.json("data.challenge_id"), "code": code}).ok()

    def test_logout_revokes_only_this_token_and_logout_all_revokes_every_token(self):
        user = self.make_user()
        phone, laptop = self.as_user(user), self.as_user(user)
        self.post("auth/logout", {}, phone).assert_status(204)
        self.assertEqual(user.tokens().count(), 1)
        self.post("auth/logout-all", {}, laptop).assert_status(204)
        self.assertEqual(user.tokens().count(), 0)

    @override_settings(TOKEN_EXPIRATION_MINUTES=720)  # the .env.example value Laravel's tests ran with
    def test_tokens_expire_after_a_working_day(self):
        headers = self.sign_in(self.make_user(password="secret123"), "secret123")
        travel(721 * 60)
        self.get("auth/me", headers).unauthorized().path("error.code", "unauthenticated")

    def test_a_suspended_account_is_locked_out_at_once(self):
        user = self.user_with_role("customer", password="secret123")
        headers = self.as_user(user)
        user.status = User.STATUS_SUSPENDED
        user.save()
        self.get("auth/me", headers).forbidden().path("error.code", "account_suspended")
        self.post("auth/login", {"phone": user.phone, "password": "secret123"}).forbidden()
        user.unsuspend()
        self.as_user(user)
        user.suspend("اختبار")
        self.assertEqual(user.tokens().count(), 0)

    def test_a_challenge_opened_before_a_suspension_can_not_be_completed(self):
        user = self.make_user(password="secret123")
        ch = self.post("auth/login", {"phone": user.phone, "password": "secret123"}).json("data.challenge_id")
        user.suspend("اختبار")
        self.post("auth/login/verify", {"challenge_id": ch, "code": self.sms().last_code_for(user.phone)}).assert_status(422)
        self.assertEqual(user.tokens().count(), 0)

    def test_login_is_rate_limited_per_phone(self):
        user = self.make_user(password="secret123")
        for _ in range(5):
            self.post("auth/login", {"phone": user.phone, "password": "wrong1234"})
        self.post("auth/login", {"phone": user.phone, "password": "secret123"}).error(429, "too_many_requests")


class PasswordTest(BankTestCase):
    def test_forgot_password_answers_the_same_for_unknown_numbers(self):
        self.make_user(phone="+963933123456")
        known = self.post("auth/password/forgot", {"phone": "0933123456"}).assert_status(202)
        unknown = self.post("auth/password/forgot", {"phone": "0944000000"}).assert_status(202)
        self.assertEqual(known.json("data"), unknown.json("data"))
        self.assertEqual(len(self.sms().messages), 1)
        self.assertEqual(self.sms().messages[0]["to"], "+963933123456")
        self.post("auth/password/forgot", {"phone": "0933123456"}).assert_status(202).path("data", unknown.json("data"))

    def test_reset_sets_the_password_and_signs_out_every_device(self):
        user = self.make_user(phone="+963933123456", password="oldpass123", phone_verified_at=None)
        old = self.as_user(user)
        self.post("auth/password/forgot", {"phone": "0933123456"}).assert_status(202)
        code = self.sms().last_code_for("+963933123456")
        r = self.post("auth/password/reset", {"phone": "0933 123 456", "code": code, "password": "newpass123"}).ok()
        self.assertNotIn("token", r.json("data"))
        self.get("auth/me", old).unauthorized()
        self.post("auth/login", {"phone": "0933123456", "password": "oldpass123"}).assert_status(401)
        travel(61)
        headers = self.sign_in(user, "newpass123")
        self.assertIsNotNone(self.get("auth/me", headers).ok().json("data.security_hold_until"))
        fresh = User.objects.get(pk=user.pk)
        self.assertIsNotNone(fresh.phone_verified_at)
        self.assertTrue(fresh.on_security_hold())
        entry = AuditLog.objects.get(action="auth.password_reset")
        self.assertNotIn("newpass123", json.dumps(entry.properties))
        self.post("auth/password/reset", {"phone": "0933123456", "code": code, "password": "another123"}).error(422, "code_invalid")

    def test_a_code_only_works_for_its_own_purpose(self):
        user = self.make_user(phone="+963933123456", phone_verified_at=None)
        code = identity.send_code(user.phone, "login")
        self.post("auth/password/reset", {"phone": "0933123456", "code": code, "password": "newpass123"}).error(422, "code_invalid")

    def test_reset_for_an_unknown_number_looks_like_a_wrong_code(self):
        self.post("auth/password/reset", {"phone": "0944000000", "code": "123456", "password": "newpass123"}).error(422, "code_invalid")

    def test_change_password_checks_the_current_one_and_keeps_only_this_device(self):
        user = self.make_user(password="oldpass123")
        other, headers = self.as_user(user), self.as_user(user)
        (self.post("auth/password/change", {"current_password": "wrong12345", "password": "newpass123"}, headers)
         .assert_status(422).path("error.details.current_password.0", "كلمة المرور الحالية غير صحيحة."))
        self.post("auth/password/change", {"current_password": "oldpass123", "password": "oldpass123"}, headers).invalid("password")
        self.post("auth/password/change", {"current_password": "oldpass123", "password": "newpass123"}, headers).ok()
        self.get("auth/me", headers).ok()
        self.get("auth/me", other).unauthorized()
        self.assertTrue(AuditLog.objects.filter(action="auth.password_changed").exists())

    def test_profile_update_changes_only_safe_fields(self):
        user = self.make_user(name="قديم")
        (self.patch("auth/me", {"name": "  اسم جديد ", "email": "New@Example.com", "locale": "en", "phone": "+963944111222",
                                "status": "suspended"}, self.as_user(user))
         .ok().path("data.name", "اسم جديد").path("data.email", "new@example.com").path("data.locale", "en").path("data.phone", user.phone))
        self.assertTrue(User.objects.get(pk=user.pk).is_active())


class PinTest(BankTestCase):
    def test_a_pin_is_set_hashed_and_changing_it_needs_the_current_one(self):
        user = self.customer_with_wallet()
        h = self.as_user(user)
        self.post("me/pin", {"pin": "٢٤٦٨١٠", "pin_confirmation": "246810"}, h).ok()
        user = User.objects.get(pk=user.pk)
        self.assertTrue(user.has_pin())
        self.assertNotEqual(user.pin_hash, "246810")
        me = self.get("auth/me", h).path("data.pin_set", True)
        self.assertNotIn("pin_hash", me.json("data"))
        self.post("me/pin", {"pin": "135792", "pin_confirmation": "135792"}, h).error(422, "current_pin_required")
        self.post("me/pin", {"pin": "135792", "pin_confirmation": "135792", "current_pin": "111222"}, h).error(422, "pin_invalid")
        self.post("me/pin", {"pin": "135792", "pin_confirmation": "135792", "current_pin": "246810"}, h).ok()
        self.assertEqual(list(AuditLog.objects.filter(action__startswith="auth.pin").order_by("id").values_list("action", flat=True)),
                         ["auth.pin_set", "auth.pin_changed"])
        self.assertNotIn("246810", json.dumps(list(AuditLog.objects.values_list("properties", flat=True))))

    def test_weak_and_mistyped_pins_are_refused(self):
        h = self.as_user(self.customer_with_wallet())
        for weak in ["111111", "123456", "654321", "345678"]:
            self.post("me/pin", {"pin": weak, "pin_confirmation": weak}, h).error(422, "pin_weak")
        self.post("me/pin", {"pin": "24681", "pin_confirmation": "24681"}, h).assert_status(422).path("error.details.pin.0", "الرقم السري من 6 أرقام.")
        self.post("me/pin", {"pin": "246810", "pin_confirmation": "246811"}, h).assert_status(422).path("error.details.pin.0", "تأكيد الرقم السري غير مطابق.")

    def test_five_wrong_pins_lock_it_and_the_lock_wins_even_over_the_right_pin(self):
        user = self.customer_with_wallet()
        identity.set_pin(user, "246810", None)
        for left in (4, 3, 2, 1):
            with self.assertRaises(DomainError) as e:
                identity.verify_pin(user, "000001")
            self.assertEqual(e.exception.code, "pin_invalid")
            self.assertEqual(e.exception.details["attempts_left"], left)
        with self.assertRaises(DomainError) as e:
            identity.verify_pin(user, "000001")
        self.assertEqual((e.exception.code, e.exception.status), ("pin_locked", 423))
        with self.assertRaises(DomainError) as e:
            identity.verify_pin(user, "246810")
        self.assertEqual(e.exception.code, "pin_locked")
        travel(31 * 60)
        identity.verify_pin(user, "246810")
        self.assertEqual(User.objects.get(pk=user.pk).pin_failed_attempts, 0)
        self.assertTrue(AuditLog.objects.filter(action="auth.pin_locked").exists())

    def test_a_forgotten_pin_is_reset_by_sms_and_starts_a_security_hold(self):
        user = self.customer_with_wallet()
        identity.set_pin(user, "246810", None)
        h = self.as_user(user)
        self.post("me/pin/forgot", {}, h).ok()
        code = self.sms().last_code_for(user.phone)
        self.post("me/pin/reset", {"code": "000000", "pin": "135792", "pin_confirmation": "135792"}, h).error(422, "code_invalid")
        self.post("me/pin/reset", {"code": code, "pin": "135792", "pin_confirmation": "135792"}, h).ok()
        user = User.objects.get(pk=user.pk)
        self.assertTrue(user.on_security_hold())
        self.assertIsNotNone(self.get("wallet", h).json("data.security_hold_until"))
        identity.verify_pin(user, "135792")
        travel(25 * 3600)
        self.assertFalse(User.objects.get(pk=user.pk).on_security_hold())
