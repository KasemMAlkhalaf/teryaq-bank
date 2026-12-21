from io import StringIO

from django.core.management import call_command

from bank import ledger
from bank.models import BillPayment, LedgerAccount
from bank.shared.clock import travel
from bank.tests.base import BankTestCase


def balance(account):
    return LedgerAccount.objects.get(pk=account.pk).balance_minor


class BillPaymentTest(BankTestCase):
    """The fake biller: account …0 nothing due, …1 unknown, …8 no answer, …9 refuses."""

    def test_inquiry_then_payment_with_pin_moves_the_money_to_the_billers_account(self):
        user = self.with_pin(self.customer_with_wallet(50_000_000))
        h = self.as_user(user)
        self.get("bills/billers", h).ok().path("data.0.code", "demo-electricity")
        self.post("bills/inquiry", {"biller": "demo-electricity", "account": "12345670"}, h).error(422, "no_bill_due")
        self.post("bills/inquiry", {"biller": "demo-electricity", "account": "12345671"}, h).error(422, "bill_not_found")
        self.post("bills/inquiry", {"biller": "demo-electricity", "account": "abc"}, h).error(422, "account_invalid")
        bill = self.post("bills/inquiry", {"biller": "demo-electricity", "account": "١٢٣٤٥٦٧٢"}, h).ok().path("data.account", "12345672").json("data")

        body = {"biller": "demo-electricity", "account": "12345672", "amount_minor": bill["amount_minor"], "pin": "246810"}
        self.post("bills/pay", {**body, "amount_minor": bill["amount_minor"] - 100}, self.money_headers(user)).error(409, "amount_mismatch")
        paid = self.post("bills/pay", body, self.money_headers(user, "bill-key-0001")).created().path("data.status", "paid").json("data")
        self.post("bills/pay", body, self.money_headers(user, "bill-key-0001")).created().path("data.id", paid["id"])

        self.assertTrue(paid["biller_reference"].startswith("DEMO-"))
        self.assertEqual(balance(user.wallet), 50_000_000 - bill["amount_minor"])
        self.assertEqual(self.system("SYS-BILLERS-PAYABLE").balance_minor, bill["amount_minor"])
        self.get("wallet/transactions", h).path("data.0.type", "payment").path("data.0.counterparty.name", "الكهرباء (تجريبي)")
        self.get("bills/payments", h).path("data.0.biller_name", "الكهرباء (تجريبي)")

    def test_a_refused_payment_is_refunded_at_once(self):
        user = self.with_pin(self.customer_with_wallet(50_000_000))
        amount = self.post("bills/inquiry", {"biller": "demo-water", "account": "7777779"}, self.as_user(user)).json("data.amount_minor")
        self.post("bills/pay", {"biller": "demo-water", "account": "7777779", "amount_minor": amount, "pin": "246810"}, self.money_headers(user)) \
            .created().path("data.status", "refunded").path("data.failure_reason", "رفضت الجهة الدفعة (تجريبي).")
        self.assertEqual(balance(user.wallet), 50_000_000)
        self.assertEqual(self.system("SYS-BILLERS-PAYABLE").balance_minor, 0)
        self.assertTrue(ledger.verify()["ok"])

    def test_no_answer_stays_processing_until_the_biller_confirms(self):
        user = self.with_pin(self.customer_with_wallet(50_000_000))
        amount = self.post("bills/inquiry", {"biller": "demo-electricity", "account": "5555558"}, self.as_user(user)).json("data.amount_minor")
        self.post("bills/pay", {"biller": "demo-electricity", "account": "5555558", "amount_minor": amount, "pin": "246810"}, self.money_headers(user)) \
            .created().path("data.status", "processing")
        self.assertEqual(balance(user.wallet), 50_000_000 - amount)
        self.get("admin/bill-payments", self.as_user(self.user_with_role("support"))).ok().path("meta.total", 1)
        travel(3 * 60)
        out = StringIO()
        call_command("bills_reconcile", stdout=out)
        self.assertIn("Paid: 1, refunded: 0, still unknown: 0", out.getvalue())
        self.assertEqual(BillPayment.objects.get().status, "paid")

    def test_top_ups_allow_any_amount_and_limits_still_apply(self):
        user = self.with_pin(self.customer_with_wallet(100_000_000))
        body = {"biller": "demo-mobile", "account": "0933123456", "amount_minor": 500_000, "pin": "246810"}
        self.post("bills/pay", body, self.money_headers(user)).created().path("data.status", "paid")
        self.post("bills/pay", {**body, "amount_minor": 60_000_000}, self.money_headers(user)).error(422, "limit_daily")
        self.post("bills/pay", {**body, "pin": "000000"}, self.money_headers(user)).error(422, "pin_invalid")
