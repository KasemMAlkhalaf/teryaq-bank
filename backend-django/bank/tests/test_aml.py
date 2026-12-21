import uuid
from datetime import timedelta

from bank import transfers
from bank.models import AmlAlert, AuditLog, LedgerAccount, User
from bank.shared.clock import now
from bank.tests.base import BankTestCase


class AmlTest(BankTestCase):
    def send(self, sender, to, amount):
        transfers.send(User.objects.get(pk=sender.pk), to.phone, amount, None, "246810", str(uuid.uuid4()))

    def seasoned(self, balance):
        """Level-2 customers whose accounts are older than the new-account window."""
        user = self.with_pin(self.customer_with_wallet(balance, kyc_level=2))
        LedgerAccount.objects.filter(pk=user.wallet.pk).update(created_at=now() - timedelta(days=61))
        return user

    def test_a_large_transfer_raises_a_high_alert_and_payments_still_go_through(self):
        a, b = self.seasoned(600_000_000), self.seasoned(0)
        self.send(a, b, 50_000_000)
        alerts = list(AmlAlert.objects.filter(rule="large_transaction").order_by("id"))
        self.assertEqual(len(alerts), 2)
        self.assertEqual(alerts[0].severity, "high")
        self.assertEqual(LedgerAccount.objects.get(pk=b.wallet.pk).balance_minor, 50_000_000)

    def test_structuring_and_velocity_raise_one_alert_each_per_window(self):
        a, b = self.seasoned(800_000_000), self.seasoned(0)
        for _ in range(4):
            self.send(a, b, 45_000_000)
        self.assertEqual(AmlAlert.objects.filter(rule="structuring").count(), 1)
        self.assertEqual(AmlAlert.objects.filter(rule="large_transaction").count(), 0)
        c = self.seasoned(10_000_000)
        for _ in range(12):
            self.send(c, b, 100_000)
        self.assertEqual(AmlAlert.objects.filter(rule="velocity", user_id=c.id).count(), 1)

    def test_a_new_account_moving_a_lot_is_flagged(self):
        new = self.with_pin(self.customer_with_wallet(30_000_000, kyc_level=2))
        self.send(new, self.seasoned(0), 25_000_000)
        self.assertEqual(AmlAlert.objects.filter(rule="new_account", user_id=new.id).count(), 1)

    def test_compliance_clears_or_escalates_with_a_note(self):
        a = self.seasoned(600_000_000)
        self.send(a, self.seasoned(0), 50_000_000)
        alert = AmlAlert.objects.filter(user_id=a.id).first()
        compliance = self.as_user(self.user_with_role("compliance"))
        self.get("admin/aml/alerts", self.as_user(self.user_with_role("support"))).forbidden()
        self.get("admin/aml/alerts", compliance).ok().path("meta.total", 2).path("data.0.rule_label", "عملية كبيرة")
        self.post(f"admin/aml/alerts/{alert.id}/resolve", {"resolution": "escalated"}, compliance).assert_status(422)
        self.post(f"admin/aml/alerts/{alert.id}/resolve", {"resolution": "escalated", "note": "مصدر الأموال غير واضح"}, compliance) \
            .ok().path("data.status", "escalated")
        self.post(f"admin/aml/alerts/{alert.id}/resolve", {"resolution": "cleared", "note": "مرة ثانية"}, compliance).assert_status(409)
        self.assertTrue(AuditLog.objects.filter(action="aml.alert_escalated", subject_id=alert.id).exists())
