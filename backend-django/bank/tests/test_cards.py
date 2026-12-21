import json
import time
import uuid

from django.test import Client

from bank import ledger, webhooks
from bank.models import AuditLog, Card, LedgerAccount, User
from bank.tests.base import BankTestCase, Resp


def balance(account):
    return LedgerAccount.objects.get(pk=account.pk).balance_minor


class CardTest(BankTestCase):
    def issuer(self, type, data, secret="test_card_secret"):
        body = json.dumps({"type": type, "data": data})
        sig = webhooks.signature(secret, int(time.time()), body)
        return Resp(self, Client().post("/api/v1/card-issuer/events", body, content_type="application/json", HTTP_ISSUER_SIGNATURE=sig))

    def card(self, bal=10_000_000):
        user = self.with_pin(self.customer_with_wallet(bal, kyc_level=2))
        cid = self.post("cards", {"pin": "246810"}, self.as_user(user)).created().json("data.id")
        return Card.objects.select_related("user", "wallet").get(pk=cid)

    def buy(self, card, amount, auth=None):
        return self.issuer("authorization.request", {
            "authorization_id": auth or "auth_" + uuid.uuid4().hex[:13], "card_token": card.issuer_token,
            "amount_minor": amount, "currency": "SYP", "merchant_name": "متجر إلكتروني (تجريبي)", "merchant_category": "5999",
        })

    def test_only_identity_checked_customers_get_a_card_and_only_its_last_four_digits_are_kept(self):
        level1 = self.with_pin(self.customer_with_wallet())
        self.post("cards", {"pin": "246810"}, self.as_user(level1)).forbidden().path("error.code", "kyc_level_2_required")
        card = self.card()
        r = self.get("cards", self.as_user(card.user)).ok().path("data.0.masked", "•••• •••• •••• " + card.last4)
        self.assertNotIn("issuer_token", r.json("data.0"))
        cols = [c[0] for c in self.sql("select column_name from information_schema.columns where table_name = 'cards'")]
        self.assertNotIn("pan", cols)
        self.assertNotIn("cvv", cols)

    def test_an_approved_purchase_debits_the_wallet_once_even_if_the_issuer_retries(self):
        card = self.card(10_000_000)
        self.buy(card, 2_500_000, "auth_1").ok().path("data.approved", True)
        self.buy(card, 2_500_000, "auth_1").ok().path("data.approved", True)
        self.assertEqual(balance(card.wallet), 7_500_000)
        self.assertEqual(self.system("SYS-CARD-SETTLEMENT").balance_minor, 2_500_000)
        self.get(f"cards/{card.id}/transactions", self.as_user(card.user)).count(1).path("data.0.status", "approved")
        self.get("wallet/transactions", self.as_user(card.user)).path("data.0.counterparty.name", "متجر إلكتروني (تجريبي)")
        self.issuer("authorization.reversal", {"authorization_id": "auth_1"}).path("data.status", "reversed")
        self.issuer("authorization.reversal", {"authorization_id": "auth_1"}).path("data.status", "reversed")
        self.assertEqual(balance(card.wallet), 10_000_000)
        self.assertTrue(ledger.verify()["ok"])

    def test_declines_balance_card_limit_frozen_card_and_frozen_wallet(self):
        card = self.card(60_000_000)
        h = self.as_user(card.user)
        self.buy(card, 70_000_000).path("data.approved", False).path("data.decline_code", "insufficient_funds")
        self.buy(card, 40_000_000).path("data.approved", True)
        self.buy(card, 15_000_000).path("data.decline_code", "card_daily_limit")
        self.post(f"cards/{card.id}/status", {"action": "freeze"}, h).ok().path("data.status", "frozen")
        self.buy(card, 1_000_000).path("data.decline_code", "card_inactive")
        self.post(f"cards/{card.id}/status", {"action": "unfreeze"}, h).ok()
        LedgerAccount.objects.filter(pk=card.wallet_id).update(status="frozen")
        self.buy(card, 1_000_000).path("data.decline_code", "account_frozen")
        self.assertEqual(balance(card.wallet), 20_000_000)
        self.get(f"cards/{card.id}/transactions", h).path("data.0.decline_reason", "المحفظة مجمّدة")

    def test_unsigned_or_forged_issuer_requests_are_refused(self):
        card = self.card()
        self.post("card-issuer/events", {"type": "authorization.request", "data": []}).assert_status(401)
        self.issuer("authorization.request", {"authorization_id": "x", "card_token": card.issuer_token, "amount_minor": 100, "currency": "SYP", "merchant_name": "x"},
                    "wrong_secret").assert_status(401)
        self.assertEqual(balance(card.wallet), 10_000_000)

    def test_staff_see_a_customers_cards_and_compliance_can_freeze_one(self):
        card = self.card()
        self.buy(card, 1_000_000)
        self.get(f"admin/cards?user_id={card.user_id}", self.as_user(self.user_with_role("support"))).ok() \
            .path("data.0.last4", card.last4).count(1, "data.0.transactions")
        self.post(f"admin/cards/{card.id}/status", {"action": "freeze"}, self.as_user(self.user_with_role("support"))).forbidden()
        self.post(f"admin/cards/{card.id}/status", {"action": "freeze"}, self.as_user(self.user_with_role("compliance"))).ok().path("data.status", "frozen")
        self.assertTrue(AuditLog.objects.filter(action="card.freeze").exists())
