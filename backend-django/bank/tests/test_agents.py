import re
from io import StringIO

from django.core.management import call_command

from bank import agents, ledger
from bank.conf import cfg
from bank.models import CashOutRequest, User
from bank.shared.clock import travel
from bank.tests.base import BankTestCase


def fresh(obj):
    return type(obj).objects.get(pk=obj.pk)


class AgentTest(BankTestCase):
    def agent(self, fl=100_000_000):
        """An agent with [fl] minor units of float, PIN 135792."""
        user = self.with_pin(self.customer_with_wallet(), "135792")
        account = agents.register(user, "محل اختبار", self.user_with_role("admin"))
        if fl > 0:
            self.deposit(account, fl)
        return fresh(user), fresh(account)

    def test_finance_registers_an_agent_and_customers_can_not_use_the_agent_api(self):
        user = self.customer_with_wallet()
        finance = self.user_with_role("finance")
        self.post("admin/agents", {"user_id": user.id, "business_name": "محل الأمل"}, self.as_user(self.user_with_role("support"))).forbidden()
        self.post("admin/agents", {"user_id": user.id, "business_name": "محل الأمل"}, self.as_user(finance)) \
            .created().path("data.type", "agent_wallet").path("data.name", "محل الأمل")
        self.post("admin/agents", {"user_id": user.id, "business_name": "مرة ثانية"}, self.as_user(finance)).assert_status(409)
        self.get("agent", self.as_user(fresh(user))).ok().path("data.balance_minor", 0)
        self.get("agent", self.as_user(self.customer_with_wallet())).forbidden()

    def test_cash_in_moves_float_to_the_customer(self):
        agent, fl = self.agent(10_000_000)
        customer = self.customer_with_wallet(0, name="سارة محمود")
        self.post("agent/cash-in", {"to": customer.phone, "amount_minor": 4_000_000, "pin": "135792"}, self.money_headers(agent)) \
            .created().path("data.customer.name", "سارة م.").path("data.float_balance_after_minor", 6_000_000)
        self.assertEqual(fresh(customer.wallet).balance_minor, 4_000_000)
        self.get("wallet/transactions", self.as_user(customer)) \
            .path("data.0.type", "deposit").path("data.0.counterparty.name", "محل اختبار")
        self.post("agent/cash-in", {"to": customer.phone, "amount_minor": 7_000_000, "pin": "135792"}, self.money_headers(agent)) \
            .error(422, "insufficient_float")
        self.post("agent/cash-in", {"to": customer.phone, "amount_minor": 1_000_000, "pin": "000001"}, self.money_headers(agent)) \
            .error(422, "pin_invalid")
        self.assertEqual(fresh(fl).balance_minor, 6_000_000)

    def test_a_full_cash_out_hold_code_agent_payout_and_fee(self):
        agent, fl = self.agent(0)
        customer = self.with_pin(self.customer_with_wallet(5_000_000))
        # 1% fee, at least 500 SYP: 20,000 SYP costs 500 SYP.
        self.post("withdrawals/quote", {"amount_minor": 2_000_000}, self.as_user(customer)).path("data.fee_minor", 50_000)
        made = self.post("withdrawals", {"amount_minor": 2_000_000, "pin": "246810"}, self.money_headers(customer, "cashout-0001")) \
            .created().path("data.status", "pending").path("data.total_minor", 2_050_000)
        code = made.json("data.code")
        self.assertRegex(code, r"^\d{6}$")
        self.assertEqual(fresh(customer.wallet).balance_minor, 2_950_000)
        self.assertEqual(self.system("SYS-CASHOUT-HOLD").balance_minor, 2_050_000)
        self.post("withdrawals", {"amount_minor": 2_000_000, "pin": "246810"}, self.money_headers(customer, "cashout-0001")) \
            .created().path("data.id", made.json("data.id"))
        self.assertEqual(fresh(customer.wallet).balance_minor, 2_950_000)

        payout = {"phone": customer.phone, "code": code, "amount_minor": 2_000_000, "pin": "135792"}
        self.post("agent/cash-out", {**payout, "amount_minor": 2_500_000}, self.money_headers(agent)).error(422, "code_invalid")
        self.post("agent/cash-out", payout, self.money_headers(agent, "payout-0001")) \
            .ok().path("data.pay_cash_minor", 2_000_000).path("data.float_balance_after_minor", 2_000_000)
        self.post("agent/cash-out", payout, self.money_headers(agent, "payout-0001")).ok()
        self.post("agent/cash-out", payout, self.money_headers(agent, "payout-0002")).assert_status(422)

        self.assertEqual(fresh(fl).balance_minor, 2_000_000)
        self.assertEqual(self.system("SYS-FEES").balance_minor, 50_000)
        self.assertEqual(self.system("SYS-CASHOUT-HOLD").balance_minor, 0)
        self.get("withdrawals", self.as_user(customer)).path("data.0.status", "completed").path("data.0.code", None)
        self.assertTrue(ledger.verify()["ok"])

    def test_cancelled_expired_and_guessed_codes_return_the_money(self):
        agent, _ = self.agent(0)
        customer = self.with_pin(self.customer_with_wallet(10_000_000))

        def ask():
            return self.post("withdrawals", {"amount_minor": 1_000_000, "pin": "246810"}, self.money_headers(customer)).created().json("data")

        one = ask()
        self.post(f"withdrawals/{one['id']}/cancel", {}, self.as_user(customer)).ok().path("data.status", "cancelled")
        self.assertEqual(fresh(customer.wallet).balance_minor, 10_000_000)
        two = ask()
        self.post(f"withdrawals/{two['id']}/cancel", {}, self.as_user(self.customer_with_wallet())).not_found()

        travel(31 * 60)
        out = StringIO()
        call_command("cashouts_expire", stdout=out)
        self.assertIn("Released: 1", out.getvalue())
        self.assertEqual(CashOutRequest.objects.get(pk=two["id"]).status, "expired")
        self.assertEqual(fresh(customer.wallet).balance_minor, 10_000_000)

        three = ask()
        for _ in range(5):
            wrong = "111111" if three["code"] == "000000" else "000000"
            self.post("agent/cash-out", {"phone": customer.phone, "code": wrong, "amount_minor": 1_000_000, "pin": "135792"},
                      self.money_headers(agent)).assert_status(422)
        self.assertEqual(CashOutRequest.objects.get(pk=three["id"]).status, "cancelled")
        self.assertEqual(fresh(customer.wallet).balance_minor, 10_000_000)
        self.assertEqual(self.system("SYS-CASHOUT-HOLD").balance_minor, 0)

        self.post("transfers/preview", {"to": agent.phone, "amount_minor": 100_000}, self.as_user(customer)) \
            .path("data.remaining.daily_out_minor", cfg("kyc.levels.1.daily_out_minor"))
        self.assertTrue(ledger.verify()["ok"])

    def test_float_is_bought_through_the_two_person_rule(self):
        _, fl = self.agent(0)
        finance, other = self.user_with_role("finance"), self.user_with_role("finance")
        rid = self.post("admin/ledger/requests", {
            "type": "agent_float",
            "payload": {"account": fl.number, "amount_minor": 30_000_000, "bank_receipt": "R-778"},
            "reason": "إيداع نقدي في الفرع",
        }, self.as_user(finance)).created().path("data.status", "pending").json("data.id")
        self.assertEqual(fresh(fl).balance_minor, 0)

        self.post(f"admin/ledger/requests/{rid}/approve", {}, self.as_user(finance)).forbidden().path("error.code", "four_eyes")
        self.post(f"admin/ledger/requests/{rid}/approve", {}, self.as_user(self.user_with_role("compliance"))).forbidden()
        r = self.post(f"admin/ledger/requests/{rid}/approve", {"note": "طابق الإيصال"}, self.as_user(other)).ok().path("data.status", "approved")
        self.assertTrue(r.json("data.entry").startswith("TB"))
        self.assertEqual(fresh(fl).balance_minor, 30_000_000)

        self.post(f"admin/ledger/requests/{rid}/approve", {}, self.as_user(other)).assert_status(409)
        self.post("admin/ledger/requests", {"type": "agent_float", "payload": {"account": self.customer_with_wallet().wallet.number, "amount_minor": 5, "bank_receipt": "x"}, "reason": "خطأ متعمد"},
                  self.as_user(finance)).assert_status(422).path("error.details.account.0", "الحساب ليس رصيد وكيل.")
