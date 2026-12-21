import hashlib
import hmac
import json
import re
import uuid
from datetime import datetime, timedelta
from io import StringIO
from zoneinfo import ZoneInfo

from django.core.management import call_command

from bank import ledger, merchants, webhooks
from bank.conf import cfg
from bank.models import LedgerAccount, Merchant, MerchantApiKey, PaymentIntent, PaymentMandate, User, AuditLog, WebhookDelivery
from bank.shared.clock import now, travel
from bank.tests.base import BankTestCase


def fresh(obj):
    return type(obj).objects.get(pk=obj.pk)


def balance(account):
    return LedgerAccount.objects.get(pk=account.pk).balance_minor


class MerchantCase(BankTestCase):
    def active_merchant(self, name="متجر الاختبار"):
        """An approved merchant (fee 1%) with an API key whose webhooks go to https://shop.test/hooks."""
        owner = self.with_pin(self.customer_with_wallet(0, kyc_level=2), "135792")
        merchant = merchants.apply(owner, name, "online")
        merchants.approve(self.user_with_role("compliance"), merchant, 100)
        _, secret, whsec = merchants.create_key(owner, fresh(merchant), "الخادم", "https://shop.test/hooks")
        return {"owner": fresh(owner), "merchant": fresh(merchant), "secret": secret, "webhook_secret": whsec}

    def key_headers(self, secret, key=None):
        return {"Authorization": f"Bearer {secret}", "Idempotency-Key": key or str(uuid.uuid4())}

    def sent(self, event):
        return [c for c in self.webhook_calls if c["headers"]["Teryaq-Event"] == event]


class MerchantOnboardingTest(MerchantCase):
    def test_an_identity_checked_customer_applies_and_compliance_approves(self):
        level1 = self.customer_with_wallet()
        self.post("merchants", {"name": "مطعم الياسمين", "category": "food"}, self.as_user(level1)).forbidden().path("error.code", "kyc_level_2_required")
        owner = self.customer_with_wallet(0, kyc_level=2)
        mid = self.post("merchants", {"name": "مطعم الياسمين", "category": "food"}, self.as_user(owner)) \
            .created().path("data.status", "pending").path("data.qr_payload", None).json("data.id")
        self.post("merchants", {"name": "ثاني", "category": "food"}, self.as_user(owner)).assert_status(409)

        self.post(f"admin/merchants/{mid}/approve", {}, self.as_user(self.user_with_role("support"))).forbidden()
        compliance = self.as_user(self.user_with_role("compliance"))
        self.get("admin/merchants", compliance).path("meta.total", 1).path("data.0.owner.kyc_level", 2)
        self.post(f"admin/merchants/{mid}/approve", {"fee_bp": 150}, compliance).ok().path("data.status", "active").path("data.fee_bp", 150)
        mine = self.get("merchants/mine", self.as_user(owner)).ok().path("data.wallet.balance_minor", 0)
        self.assertEqual(mine.json("data.qr_payload"), "teryaqpay://m/" + mine.json("data.code"))
        self.assertTrue(AuditLog.objects.filter(action="merchant.approved").exists())

    def test_api_keys_show_their_secret_once_and_are_checked_by_hash(self):
        m = self.active_merchant()
        owner, h = m["owner"], self.as_user(m["owner"])
        self.post("merchants/mine/api-keys", {"name": "خادم", "webhook_url": "http://insecure.test/x"}, h).assert_status(422)
        made = self.post("merchants/mine/api-keys", {"name": "خادم المتجر", "webhook_url": "https://shop.test/hooks"}, h).created().json("data")
        self.assertTrue(made["secret"].startswith(made["key_id"] + "."))
        self.assertTrue(made["webhook_secret"].startswith("whsec_"))
        raw = made["secret"].split(".")[1]
        lst = self.get("merchants/mine/api-keys", h).ok()
        self.assertNotIn(raw, lst.content.decode())
        self.assertNotEqual(MerchantApiKey.objects.get(pk=made["id"]).secret_hash, raw)

        self.get("merchant-api/payments", {"Authorization": "Bearer " + made["secret"]}).ok()
        self.get("merchant-api/payments", {"Authorization": f"Bearer {made['key_id']}.wrong"}).unauthorized().path("error.code", "invalid_api_key")
        self.get("merchant-api/payments", self.as_user(owner)).unauthorized()
        self.delete(f"merchants/mine/api-keys/{made['id']}", {}, h).ok()
        self.get("merchant-api/payments", {"Authorization": "Bearer " + made["secret"]}).unauthorized()

        compliance = self.as_user(self.user_with_role("compliance"))
        other = self.post("merchants/mine/api-keys", {"name": "ثاني"}, h).json("data.secret")
        self.post(f"admin/merchants/{m['merchant'].id}/suspend", {"reason": "شكاوى متكررة"}, compliance).ok()
        self.get("merchant-api/payments", {"Authorization": f"Bearer {other}"}).forbidden().path("error.code", "merchant_inactive")


class AppPaymentRequestTest(MerchantCase):
    def test_the_owner_asks_the_customer_pays_and_the_owner_sees_it(self):
        m = self.active_merchant()
        owner = m["owner"]
        customer = self.with_pin(self.customer_with_wallet(500_000))
        asked = self.post("merchants/mine/payments", {"amount_minor": 100_000, "description": "قهوة"}, self.money_headers(owner, "receive-0001")) \
            .created().path("data.status", "requires_payment").path("data.source", "app").json("data")
        self.post("merchants/mine/payments", {"amount_minor": 100_000, "description": "قهوة"}, self.money_headers(owner, "receive-0001")) \
            .created().path("data.id", asked["id"])
        self.post("merchants/mine/payments", {"amount_minor": 200_000}, self.money_headers(owner, "receive-0001")).assert_status(409)

        self.post(f"pay/intents/{asked['id']}", {"pin": "246810"}, self.money_headers(customer, "tap-00001")).ok()
        self.get(f"merchants/mine/payments/{asked['id']}", self.as_user(owner)).ok().path("data.status", "succeeded").path("data.net_minor", 99_000)
        self.assertEqual(balance(m["merchant"].wallet), 99_000)

        late = self.with_pin(self.customer_with_wallet(500_000))
        self.post(f"pay/intents/{asked['id']}", {"pin": "246810"}, self.money_headers(late, "tap-00002")).error(409, "payment_already_paid")
        self.assertEqual(balance(late.wallet), 500_000)
        self.assertTrue(ledger.verify()["ok"])

    def test_it_ends_after_five_minutes_or_when_the_owner_cancels(self):
        owner = self.active_merchant()["owner"]
        customer = self.with_pin(self.customer_with_wallet(500_000))

        def ask(key):
            return self.post("merchants/mine/payments", {"amount_minor": 100_000}, self.money_headers(owner, key)).created().json("data.id")

        def pay(pid, key):
            return self.post(f"pay/intents/{pid}", {"pin": "246810"}, self.money_headers(customer, key))

        cancelled = ask("receive-0001")
        self.post(f"merchants/mine/payments/{cancelled}/cancel", {}, self.as_user(owner)).ok().path("data.status", "cancelled")
        pay(cancelled, "tap-00001").error(409, "payment_not_payable")
        old = ask("receive-0002")
        travel(6 * 60)
        pay(old, "tap-00002").error(409, "payment_not_payable")
        self.assertEqual(merchants.expire_overdue(), 1)
        self.assertEqual(balance(customer.wallet), 500_000)

    def test_only_the_owner_sees_and_cancels_and_server_requests_stay_with_the_server(self):
        m = self.active_merchant()
        owner, secret = m["owner"], m["secret"]
        other = self.active_merchant("متجر آخر")["owner"]
        customer = self.customer_with_wallet(0)
        pid = self.post("merchants/mine/payments", {"amount_minor": 100_000}, self.money_headers(owner, "receive-0001")).json("data.id")
        self.get(f"merchants/mine/payments/{pid}", self.as_user(other)).not_found()
        self.post(f"merchants/mine/payments/{pid}/cancel", {}, self.as_user(other)).not_found()
        self.post("merchants/mine/payments", {"amount_minor": 100_000}, self.money_headers(customer, "receive-0002")).not_found().path("error.code", "merchant_not_found")
        order = self.post("merchant-api/payments", {"amount_minor": 100_000, "reference": "TM-1"}, self.key_headers(secret)).created().json("data.id")
        self.post(f"merchants/mine/payments/{order}/cancel", {}, self.as_user(owner)).assert_status(409)


class PaymentTest(MerchantCase):
    def test_a_merchant_server_creates_a_payment_and_a_customer_pays_it_by_qr(self):
        m = self.active_merchant("متجر ترياق التجريبي")
        secret, whsec = m["secret"], m["webhook_secret"]
        customer = self.with_pin(self.customer_with_wallet(1_000_000))
        intent = self.post("merchant-api/payments", {"amount_minor": 250_000, "reference": "TM-1001", "description": "طلب رقم TM-1001"},
                           self.key_headers(secret, "order-TM-1001")).created().path("data.status", "requires_payment").json("data")
        self.assertEqual(intent["qr_payload"], "teryaqpay://pay/" + intent["id"])
        self.post("merchant-api/payments", {"amount_minor": 250_000, "reference": "TM-1001"}, self.key_headers(secret, "order-TM-1001")) \
            .created().path("data.id", intent["id"])
        self.get(f"pay/intents/{intent['id']}", self.as_user(customer)).ok() \
            .path("data.merchant.name", "متجر ترياق التجريبي").path("data.payable", True)

        self.post(f"pay/intents/{intent['id']}", {"pin": "111111"}, self.money_headers(customer)).error(422, "pin_invalid")
        receipt = self.post(f"pay/intents/{intent['id']}", {"pin": "246810"}, self.money_headers(customer, "pay-key-0001")) \
            .ok().path("data.amount_minor", 250_000).path("data.balance_after_minor", 750_000)
        self.post(f"pay/intents/{intent['id']}", {"pin": "246810"}, self.money_headers(customer, "pay-key-0001")) \
            .ok().path("data.reference", receipt.json("data.reference"))
        self.post(f"pay/intents/{intent['id']}", {"pin": "246810"}, self.money_headers(customer, "pay-key-0002")).error(409, "payment_already_paid")

        self.assertEqual(balance(m["merchant"].wallet), 247_500)
        self.assertEqual(self.system("SYS-FEES").balance_minor, 2_500)
        self.get(f"merchant-api/payments/{intent['id']}", self.key_headers(secret)).path("data.status", "succeeded").path("data.net_minor", 247_500)
        self.get("wallet/transactions", self.as_user(customer)).path("data.0.type", "payment").path("data.0.counterparty.name", "متجر ترياق التجريبي")

        ok = False
        for c in self.sent("payment.succeeded"):
            mt = re.match(r"^t=(\d+),v1=([0-9a-f]{64})$", c["headers"]["Teryaq-Signature"])
            body = json.loads(c["body"])
            good = hmac.compare_digest(hmac.new(whsec.encode(), f"{mt[1]}.{c['body']}".encode(), hashlib.sha256).hexdigest(), mt[2])
            ok = ok or (c["url"] == "https://shop.test/hooks" and good and body["data"]["id"] == intent["id"] and body["data"]["reference"] == "TM-1001")
        self.assertTrue(ok, self.webhook_calls)
        self.assertEqual(WebhookDelivery.objects.order_by("id").first().status, "delivered")
        self.assertTrue(ledger.verify()["ok"])

    def test_paying_a_shop_qr_with_a_typed_amount(self):
        m = self.active_merchant("بقالة الحي")
        merchant, owner = m["merchant"], m["owner"]
        customer = self.with_pin(self.customer_with_wallet(500_000))
        self.get(f"pay/merchants/{merchant.code}", self.as_user(customer)).path("data.name", "بقالة الحي")
        body = {"amount_minor": 120_000, "note": "خضار", "pin": "246810"}
        self.post(f"pay/merchants/{merchant.code}", body, self.money_headers(customer, "shop-key-0001")).ok().path("data.merchant", "بقالة الحي")
        self.post(f"pay/merchants/{merchant.code}", body, self.money_headers(customer, "shop-key-0001")).ok()
        self.assertEqual(balance(customer.wallet), 380_000)
        self.assertEqual(PaymentIntent.objects.filter(source="qr_static").count(), 1)
        self.post(f"pay/merchants/{merchant.code}", {"amount_minor": 50_000, "pin": "135792"}, self.money_headers(owner)).error(422, "self_payment")
        self.get("pay/merchants/NOPE1234", self.as_user(customer)).not_found()

    def test_limits_balance_and_expiry_apply_to_payments(self):
        secret = self.active_merchant()["secret"]
        customer = self.with_pin(self.customer_with_wallet(100_000_000))

        def make(amount, **extra):
            return self.post("merchant-api/payments", {"amount_minor": amount, **extra}, self.key_headers(secret)).json("data.id")

        self.post("pay/intents/" + make(150_000_000), {"pin": "246810"}, self.money_headers(customer)).error(422, "insufficient_funds")
        self.post("pay/intents/" + make(60_000_000), {"pin": "246810"}, self.money_headers(customer)).error(422, "limit_daily")
        old = make(10_000, expires_in_minutes=5)
        travel(6 * 60)
        self.post(f"pay/intents/{old}", {"pin": "246810"}, self.money_headers(customer)).error(409, "payment_not_payable")
        out = StringIO()
        call_command("payments_expire", stdout=out)
        self.assertIn("Expired: 1", out.getvalue())
        self.assertEqual(PaymentIntent.objects.get(pk=old).status, "expired")
        webhooks.flush()
        self.assertEqual(WebhookDelivery.objects.filter(event="payment.expired").count(), 1)

    def test_a_merchant_only_sees_its_own_payments_and_can_cancel_unpaid_ones(self):
        a, b = self.active_merchant("أ")["secret"], self.active_merchant("ب")["secret"]
        pid = self.post("merchant-api/payments", {"amount_minor": 50_000}, self.key_headers(a)).json("data.id")
        self.get(f"merchant-api/payments/{pid}", self.key_headers(b)).not_found()
        self.post(f"merchant-api/payments/{pid}/cancel", {}, self.key_headers(b)).not_found()
        self.post(f"merchant-api/payments/{pid}/cancel", {}, self.key_headers(a)).ok().path("data.status", "cancelled")
        self.post(f"pay/intents/{pid}", {"pin": "246810"}, self.money_headers(self.with_pin(self.customer_with_wallet(100_000)))).assert_status(409)

    def test_failed_webhooks_are_retried_with_backoff_then_given_up(self):
        self.webhook_status = 503
        m = self.active_merchant()
        pid = self.post("merchant-api/payments", {"amount_minor": 50_000}, self.key_headers(m["secret"])).json("data.id")
        self.post(f"pay/intents/{pid}", {"pin": "246810"}, self.money_headers(self.with_pin(self.customer_with_wallet(100_000)))).ok()
        d = WebhookDelivery.objects.get()
        self.assertEqual([d.status, d.attempts, d.last_response_code], ["pending", 1, 503])
        self.assertTrue(now() + timedelta(seconds=50) <= d.next_attempt_at <= now() + timedelta(seconds=70))
        for minutes in (1, 5, 30, 120, 360, 1440):
            travel((minutes + 1) * 60)
            call_command("webhooks_deliver", stdout=StringIO())
        d = fresh(d)
        self.assertEqual([d.status, d.attempts], ["failed", 7])
        self.assertEqual(PaymentIntent.objects.get(pk=pid).status, "succeeded")


class RefundAndSettlementTest(MerchantCase):
    def paid(self, amount=1_000_000):
        m = self.active_merchant()
        customer = self.with_pin(self.customer_with_wallet(2_000_000))
        pid = self.post("merchant-api/payments", {"amount_minor": amount, "reference": "TM-9"}, self.key_headers(m["secret"])).json("data.id")
        self.post(f"pay/intents/{pid}", {"pin": "246810"}, self.money_headers(customer)).ok()
        return m, customer, pid

    def test_partial_then_full_refund_returns_money_and_the_fee_share(self):
        m, customer, pid = self.paid(1_000_000)
        wallet, s = m["merchant"].wallet, m["secret"]
        body = {"amount_minor": 400_000, "reason": "قطعة ناقصة"}
        self.post(f"merchant-api/payments/{pid}/refunds", body, self.key_headers(s, "refund-key-0001")).created().path("data.amount_minor", 400_000)
        self.post(f"merchant-api/payments/{pid}/refunds", body, self.key_headers(s, "refund-key-0001")).created()
        self.assertEqual(balance(customer.wallet), 1_400_000)
        self.assertEqual(balance(wallet), 990_000 - 396_000)
        self.assertEqual(self.system("SYS-FEES").balance_minor, 6_000)

        self.post(f"merchant-api/payments/{pid}/refunds", {"amount_minor": 700_000, "reason": "أكثر من المدفوع"}, self.key_headers(s)) \
            .error(422, "refund_too_large").path("error.details.refundable_minor", 600_000)
        self.post(f"merchant-api/payments/{pid}/refunds", {"amount_minor": 600_000, "reason": "إلغاء الطلب"}, self.key_headers(s)).created()

        self.assertEqual(balance(customer.wallet), 2_000_000)
        self.assertEqual(balance(wallet), 0)
        self.assertEqual(self.system("SYS-FEES").balance_minor, 0)
        self.get(f"merchant-api/payments/{pid}", self.key_headers(s)).path("data.refunded_minor", 1_000_000).count(2, "data.refunds")
        self.assertEqual(WebhookDelivery.objects.filter(event="refund.succeeded").count(), 2)
        self.assert_db_rejects(lambda: self.sql("update payment_intents set refunded_minor = 1000001 where id = %s", [pid]))
        self.assertTrue(ledger.verify()["ok"])

    def test_a_merchant_that_paid_out_can_not_refund_beyond_its_balance(self):
        m, _, pid = self.paid(1_000_000)
        self.post("merchants/mine/payouts", {"amount_minor": 990_000, "pin": "135792"}, self.money_headers(m["owner"])).created()
        self.post(f"merchant-api/payments/{pid}/refunds", {"amount_minor": 500_000, "reason": "إرجاع"}, self.key_headers(m["secret"])).error(422, "insufficient_funds")
        self.assertEqual(balance(m["owner"].wallet), 990_000)

    def test_the_owner_refunds_from_the_app_with_the_pin(self):
        m, customer, pid = self.paid(200_000)
        self.post(f"merchants/mine/payments/{pid}/refunds", {"amount_minor": 50_000, "reason": "خصم", "pin": "000000"}, self.money_headers(m["owner"])).error(422, "pin_invalid")
        self.post(f"merchants/mine/payments/{pid}/refunds", {"amount_minor": 50_000, "reason": "خصم", "pin": "135792"}, self.money_headers(m["owner"])).created()
        self.assertEqual(balance(customer.wallet), 1_850_000)

    def test_the_daily_settlement_and_payout(self):
        m, customer, _ = self.paid(1_000_000)
        id2 = self.post("merchant-api/payments", {"amount_minor": 500_000}, self.key_headers(m["secret"])).json("data.id")
        self.post(f"pay/intents/{id2}", {"pin": "246810"}, self.money_headers(customer)).ok()
        self.post(f"merchant-api/payments/{id2}/refunds", {"amount_minor": 100_000, "reason": "خصم"}, self.key_headers(m["secret"])).created()
        h = self.as_user(m["owner"])
        self.post("merchants/mine/payouts", {"amount_minor": 300_000, "pin": "135792"}, self.money_headers(m["owner"])).created()
        today = datetime.now(ZoneInfo(cfg("timezone"))).date().isoformat()
        self.get(f"merchants/mine/settlement?date={today}", h).ok() \
            .path("data.payments.count", 2).path("data.payments.gross_minor", 1_500_000).path("data.payments.fees_minor", 15_000) \
            .path("data.refunds.amount_minor", 100_000).path("data.refunds.fees_returned_minor", 1_000) \
            .path("data.net_minor", 1_500_000 - 15_000 - 99_000).path("data.payouts_minor", 300_000) \
            .path("data.balance_minor", 1_386_000 - 300_000)
        self.get("merchants/mine/settlement?date=2020-01-01", h).path("data.payments.count", 0)


class MandateTest(MerchantCase):
    def ask(self, secret, mx=150_000, days=25):
        return self.post("merchant-api/mandates", {"max_amount_minor": mx, "interval_days": days, "description": "اشتراك النادي الشهري", "reference": "member-7"},
                         self.key_headers(secret)).created().json("data")

    def charge(self, secret, mid, amount, key=None):
        return self.post(f"merchant-api/mandates/{mid}/charges", {"amount_minor": amount, "reference": "renewal"}, self.key_headers(secret, key))

    def test_the_customer_approves_with_the_pin_and_the_merchant_charges_within_the_limits(self):
        mm = self.active_merchant("جيم الاختبار")
        secret = mm["secret"]
        customer = self.with_pin(self.customer_with_wallet(500_000))
        m = self.ask(secret)
        self.assertEqual(m["qr_payload"], "teryaqpay://mandate/" + m["id"])
        self.charge(secret, m["id"], 100_000).error(409, "mandate_inactive")
        self.get(f"pay/mandates/{m['id']}", self.as_user(customer)).ok().path("data.merchant.name", "جيم الاختبار").path("data.approvable", True)
        self.post(f"pay/mandates/{m['id']}/approve", {"pin": "111111"}, self.as_user(customer)).error(422, "pin_invalid")
        self.post(f"pay/mandates/{m['id']}/approve", {"pin": "246810"}, self.as_user(customer)).ok().path("data.status", "active")
        self.assertTrue(any(json.loads(c["body"])["data"]["id"] == m["id"] for c in self.sent("mandate.approved")))

        self.charge(secret, m["id"], 150_001).error(422, "mandate_amount_exceeded")
        paid = self.charge(secret, m["id"], 150_000, "renew-2026-12").created().path("data.status", "succeeded").path("data.mandate", m["id"]).json("data")
        self.charge(secret, m["id"], 150_000, "renew-2026-12").created().path("data.id", paid["id"])
        self.charge(secret, m["id"], 100_000).error(409, "mandate_too_soon")
        self.assertEqual(balance(customer.wallet), 350_000)
        self.assertEqual(balance(mm["merchant"].wallet), 148_500)
        travel(26 * 86400)
        self.charge(secret, m["id"], 150_000).created()
        self.assertEqual(balance(customer.wallet), 200_000)
        self.assertTrue(ledger.verify()["ok"])

    def test_the_customer_stops_it_and_no_charge_works_after_that(self):
        secret = self.active_merchant()["secret"]
        customer = self.with_pin(self.customer_with_wallet(500_000))
        stranger = self.with_pin(self.customer_with_wallet(500_000))
        m = self.ask(secret)
        self.post(f"pay/mandates/{m['id']}/approve", {"pin": "246810"}, self.as_user(customer)).ok()
        self.get(f"pay/mandates/{m['id']}", self.as_user(stranger)).not_found()
        self.post(f"pay/mandates/{m['id']}/approve", {"pin": "246810"}, self.as_user(stranger)).not_found()
        self.post(f"pay/mandates/{m['id']}/revoke", {}, self.as_user(stranger)).not_found()
        other = self.active_merchant("تاجر آخر")["secret"]
        self.charge(other, m["id"], 100_000).not_found()
        self.get("pay/mandates", self.as_user(customer)).ok().count(1)
        self.post(f"pay/mandates/{m['id']}/revoke", {}, self.as_user(customer)).ok().path("data.status", "revoked")
        self.assertTrue(any(json.loads(c["body"])["data"]["ended_by"] == "customer" for c in self.sent("mandate.revoked")))
        self.charge(secret, m["id"], 100_000).error(409, "mandate_inactive")
        self.assertEqual(balance(customer.wallet), 500_000)

    def test_a_refused_charge_leaves_nothing_behind_and_can_be_tried_again(self):
        secret = self.active_merchant()["secret"]
        customer = self.with_pin(self.customer_with_wallet(50_000))
        m = self.ask(secret)
        self.post(f"pay/mandates/{m['id']}/approve", {"pin": "246810"}, self.as_user(customer)).ok()
        self.charge(secret, m["id"], 150_000, "renew-again").error(422, "insufficient_funds")
        self.assertEqual(PaymentIntent.objects.count(), 0)
        self.assertIsNone(PaymentMandate.objects.get(pk=m["id"]).last_charged_at)
        self.deposit(customer.wallet, 200_000)
        self.charge(secret, m["id"], 150_000, "renew-again").created()

    def test_an_old_request_cannot_be_approved(self):
        secret = self.active_merchant()["secret"]
        customer = self.with_pin(self.customer_with_wallet(500_000))
        m = self.ask(secret)
        travel(25 * 3600)
        self.post(f"pay/mandates/{m['id']}/approve", {"pin": "246810"}, self.as_user(customer)).error(409, "mandate_not_pending")
        self.get(f"merchant-api/mandates/{m['id']}", self.key_headers(secret)).path("data.status", "expired")
