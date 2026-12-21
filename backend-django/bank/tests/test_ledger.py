import re
from io import StringIO

from django.core.management import call_command

from bank import ledger
from bank.conf import cfg
from bank.ledger import credit, debit
from bank.models import AuditLog, JournalEntry, LedgerAccount, LedgerRequest, User
from bank.shared.clock import now, travel
from bank.shared.errors import DomainError
from bank.tests.base import BankTestCase


def fresh(obj):
    return type(obj).objects.get(pk=obj.pk)


class LedgerTest(BankTestCase):
    def test_a_deposit_is_one_balanced_entry_and_moves_both_balances(self):
        wallet = self.customer_with_wallet().wallet
        entry = self.deposit(wallet, 50_000_000)
        self.assertEqual(entry.type, "deposit")
        self.assertRegex(entry.reference, r"^TB\d{6}[2-9A-HJ-NP-Z]{8}$")
        self.assertEqual(len(entry.lines_list()), 2)
        self.assertEqual(fresh(wallet).balance_minor, 50_000_000)
        self.assertEqual(self.system("SYS-SETTLEMENT").balance_minor, 50_000_000)
        self.assertEqual(next(l for l in entry.lines_list() if l.account_id == wallet.id).balance_after_minor, 50_000_000)
        self.assertTrue(ledger.verify()["ok"])

    def test_a_wallet_can_not_go_below_zero(self):
        a, b = self.customer_with_wallet(10_000).wallet, self.customer_with_wallet().wallet
        with self.assertRaises(DomainError) as e:
            ledger.post("transfer", "x", [debit(a, 10_001), credit(b, 10_001)])
        self.assertEqual(e.exception.code, "insufficient_funds")
        self.assertEqual(fresh(a).balance_minor, 10_000)
        self.assertEqual(JournalEntry.objects.filter(type="transfer").count(), 0)
        ledger.post("transfer", "x", [debit(a, 10_000), credit(b, 10_000)])
        self.assertEqual(fresh(a).balance_minor, 0)
        self.assertEqual(fresh(b).balance_minor, 10_000)

    def test_unbalanced_or_malformed_postings_never_reach_the_database(self):
        wallet, s = self.customer_with_wallet().wallet, self.system("SYS-SETTLEMENT")
        for postings in ([debit(s, 100), credit(wallet, 99)], [credit(wallet, 100)], [debit(s, 0), credit(wallet, 0)],
                         [debit(wallet, 100), credit(wallet, 100)]):
            with self.assertRaises(ValueError):
                ledger.post("deposit", "x", postings)
        self.assertEqual(JournalEntry.objects.count(), 0)

    def test_the_same_idempotency_key_replays_and_a_different_request_with_it_is_refused(self):
        wallet = self.customer_with_wallet().wallet
        first = self.deposit(wallet, 1_000, "agent-77-receipt-1")
        again = self.deposit(wallet, 1_000, "agent-77-receipt-1")
        self.assertEqual(first.id, again.id)
        self.assertEqual(fresh(wallet).balance_minor, 1_000)
        with self.assertRaises(DomainError) as e:
            self.deposit(wallet, 2_000, "agent-77-receipt-1")
        self.assertEqual(e.exception.code, "idempotency_conflict")
        self.assertEqual(JournalEntry.objects.count(), 1)

    def test_frozen_accounts_take_no_postings(self):
        wallet = self.customer_with_wallet().wallet
        wallet.status = "frozen"
        wallet.save()
        with self.assertRaises(DomainError) as e:
            self.deposit(wallet, 1_000)
        self.assertEqual(e.exception.code, "account_frozen")
        self.assertEqual(self.system("SYS-SETTLEMENT").balance_minor, 0)

    def test_a_reversal_is_a_new_opposite_entry_and_happens_once(self):
        wallet = self.customer_with_wallet().wallet
        dep = self.deposit(wallet, 7_000)
        rev = ledger.reverse(dep, "إدخال مكرر")
        self.assertEqual(rev.type, "reversal")
        self.assertEqual(rev.reverses_id, dep.id)
        self.assertEqual(fresh(wallet).balance_minor, 0)
        self.assertEqual(self.system("SYS-SETTLEMENT").balance_minor, 0)
        self.assertEqual(dep.lines.count(), 2)
        for entry, code in ((dep, "already_reversed"), (rev, "cannot_reverse_reversal")):
            with self.assertRaises(DomainError) as e:
                ledger.reverse(fresh(entry), "مرة أخرى")
            self.assertEqual(e.exception.code, code)
        self.assertTrue(AuditLog.objects.filter(action="ledger.entry_reversed", subject_id=dep.id).exists())

    def test_a_reversal_fails_if_the_money_was_already_spent(self):
        a, b = self.customer_with_wallet().wallet, self.customer_with_wallet().wallet
        dep = self.deposit(a, 5_000)
        ledger.post("transfer", "x", [debit(a, 5_000), credit(b, 5_000)])
        with self.assertRaises(DomainError):
            ledger.reverse(dep, "متأخر")

    def test_the_database_itself_refuses_unbalanced_entries_edits_deletes_and_overdrafts(self):
        wallet = self.customer_with_wallet().wallet
        entry = self.deposit(wallet, 1_000)
        s = self.system("SYS-SETTLEMENT")
        t = now()

        def raw_entry(ref):
            return self.sql("INSERT INTO journal_entries (reference, type, description, posted_at) VALUES (%s, 'adjustment', 'raw', %s) RETURNING id", [ref, t])[0][0]

        def unbalanced():
            i = raw_entry("TBRAW1")
            self.sql("INSERT INTO journal_lines (entry_id, account_id, currency, direction, amount_minor, balance_after_minor) VALUES "
                     "(%s, %s, 'SYP', 'debit', 500, 0), (%s, %s, 'SYP', 'credit', 400, 0)", [i, s.id, i, wallet.id])
            self.sql("SET CONSTRAINTS journal_lines_balanced IMMEDIATE")

        def single():
            i = raw_entry("TBRAW2")
            self.sql("INSERT INTO journal_lines (entry_id, account_id, currency, direction, amount_minor, balance_after_minor) VALUES (%s, %s, 'SYP', 'credit', 400, 0)", [i, wallet.id])
            self.sql("SET CONSTRAINTS journal_lines_balanced IMMEDIATE")

        self.assert_db_rejects(unbalanced)
        self.assert_db_rejects(single)
        self.assert_db_rejects(lambda: self.sql("UPDATE journal_lines SET amount_minor = 1 WHERE entry_id = %s", [entry.id]))
        self.assert_db_rejects(lambda: self.sql("DELETE FROM journal_lines WHERE entry_id = %s", [entry.id]))
        self.assert_db_rejects(lambda: self.sql("UPDATE journal_entries SET description = 'x' WHERE id = %s", [entry.id]))
        self.assert_db_rejects(lambda: self.sql("DELETE FROM journal_entries WHERE id = %s", [entry.id]))
        ins = "INSERT INTO journal_lines (entry_id, account_id, currency, direction, amount_minor, balance_after_minor) VALUES (%s, %s, %s, 'credit', %s, 0)"
        self.assert_db_rejects(lambda: self.sql(ins, [entry.id, wallet.id, "SYP", -5]))
        self.assert_db_rejects(lambda: self.sql(ins, [entry.id, wallet.id, "USD", 5]))
        self.assert_db_rejects(lambda: self.sql("UPDATE ledger_accounts SET balance_minor = -1 WHERE id = %s", [wallet.id]))
        self.assert_db_rejects(lambda: self.sql(
            "INSERT INTO ledger_accounts (number, type, owner_user_id, currency, normal_side) VALUES ('700000009999', 'customer_wallet', %s, 'SYP', 'credit')",
            [wallet.owner_id]))
        self.assertTrue(ledger.verify()["ok"])

    def test_the_verifier_catches_a_balance_changed_outside_the_ledger(self):
        wallet = self.customer_with_wallet(3_000).wallet
        self.assertTrue(ledger.verify()["ok"])
        self.sql("UPDATE ledger_accounts SET balance_minor = 999999 WHERE id = %s", [wallet.id])
        report = ledger.verify()
        self.assertFalse(report["ok"])
        self.assertEqual(report["mismatched_accounts"][0]["number"], wallet.number)
        self.assertEqual(report["mismatched_accounts"][0]["computed_minor"], 3_000)
        self.assertFalse(report["trial_balance"][0]["balanced"])
        with self.assertRaises(SystemExit) as e:
            call_command("ledger_verify", stdout=StringIO())
        self.assertEqual(e.exception.code, 1)

    def test_the_trial_balance_holds_after_many_movements(self):
        wallets = [self.customer_with_wallet(100_000).wallet for _ in range(4)]
        for i in range(1, 21):
            frm, to = fresh(wallets[i % 4]), fresh(wallets[(i + 1) % 4])
            ledger.post("transfer", f"t{i}", [debit(frm, 1_000 * i), credit(to, 1_000 * i)])
        report = ledger.verify()
        self.assertTrue(report["ok"], report)
        self.assertEqual(sum(fresh(w).balance_minor for w in wallets), 400_000)
        self.assertEqual(report["trial_balance"][0]["debit_normal_minor"], 400_000)
        call_command("ledger_verify", stdout=StringIO())


class LedgerRequestTest(BankTestCase):
    def test_a_reversal_request_undoes_an_entry_only_after_a_second_approval(self):
        customer = self.customer_with_wallet()
        dep = self.deposit(customer.wallet, 700_000)
        a, b = self.user_with_role("finance"), self.user_with_role("admin")
        rid = (self.post("admin/ledger/requests", {"type": "reversal", "payload": {"reference": dep.reference.lower()}, "reason": "إيداع مكرر"},
                         self.as_user(a)).created().path("data.amount_minor", 700_000).json("data.id"))
        self.post(f"admin/ledger/requests/{rid}/approve", {}, self.as_user(b)).ok()
        self.assertEqual(customer.wallet.balance_minor, 0)
        self.assertTrue(JournalEntry.objects.filter(reverses_id=dep.id).exists())
        self.post("admin/ledger/requests", {"type": "reversal", "payload": {"reference": dep.reference}, "reason": "مرة ثانية"},
                  self.as_user(a)).assert_status(422)

    def test_an_adjustment_that_would_overdraw_is_recorded_as_failed(self):
        customer = self.customer_with_wallet(1_000)
        a, b = self.user_with_role("finance"), self.user_with_role("finance")
        rid = self.post("admin/ledger/requests", {
            "type": "adjustment", "payload": {"debit_account": customer.wallet.number, "credit_account": "SYS-SUSPENSE", "amount_minor": 5_000},
            "reason": "استرجاع مبلغ أُضيف خطأ"}, self.as_user(a)).created().json("data.id")
        self.post(f"admin/ledger/requests/{rid}/approve", {}, self.as_user(b)).error(422, "insufficient_funds")
        self.assertEqual(LedgerRequest.objects.get(pk=rid).status, "failed")
        self.assertEqual(customer.wallet.balance_minor, 1_000)
        self.assertTrue(ledger.verify()["ok"])

    def test_rejection_needs_a_note_and_the_database_refuses_self_approval(self):
        customer = self.customer_with_wallet(1_000)
        a, b = self.user_with_role("finance"), self.user_with_role("finance")
        rid = self.post("admin/ledger/requests", {
            "type": "adjustment", "payload": {"debit_account": "SYS-SUSPENSE", "credit_account": customer.wallet.number, "amount_minor": 500},
            "reason": "تعويض عميل"}, self.as_user(a)).json("data.id")
        self.post(f"admin/ledger/requests/{rid}/reject", {}, self.as_user(b)).assert_status(422)
        self.post(f"admin/ledger/requests/{rid}/reject", {"note": "لا يوجد مستند"}, self.as_user(b)).ok().path("data.status", "rejected")
        self.assert_db_rejects(lambda: self.sql("UPDATE ledger_requests SET reviewed_by = %s WHERE id = %s", [a.id, rid]))
        self.assertEqual(list(AuditLog.objects.filter(subject_type="ledger_request").order_by("id").values_list("action", flat=True)),
                         ["ledger.request_created", "ledger.request_rejected"])


class AdminLedgerTest(BankTestCase):
    def test_customers_can_not_read_the_books(self):
        c = self.customer_with_wallet(1_000)
        self.get("admin/ledger/accounts", self.as_user(c)).forbidden()
        self.get(f"admin/ledger/accounts/{c.wallet.id}", self.as_user(c)).forbidden()
        self.get("admin/ledger/verify").unauthorized()

    def test_staff_search_accounts_by_number_phone_or_name(self):
        sara = self.customer_with_wallet(1_000, name="سارة", phone="+963933123456")
        self.customer_with_wallet(2_000, name="خالد")
        h = self.as_user(self.user_with_role("support"))
        self.get("admin/ledger/accounts", h).ok().path("meta.total", 8).path("data.0.type", "system")
        self.get("admin/ledger/accounts?search=0933 123 456", h).path("meta.total", 1).path("data.0.owner.name", "سارة")
        self.get("admin/ledger/accounts?search=" + sara.wallet.number[:12], h).path("meta.total", 1)
        self.get("admin/ledger/accounts?search=خالد", h).path("meta.total", 1)
        self.get("admin/ledger/accounts?type=customer_wallet", h).path("meta.total", 2)

    def test_opening_a_customer_account_is_audited_and_shows_its_statement_and_entries(self):
        c = self.customer_with_wallet()
        entry = self.deposit(c.wallet, 4_000)
        support = self.user_with_role("support")
        h = self.as_user(support)
        self.get(f"admin/ledger/accounts/{c.wallet.id}", h).ok().path("data.balance_minor", 4_000).path("data.owner.phone", c.phone)
        self.assertTrue(AuditLog.objects.filter(action="account.viewed", actor_id=support.id).exists())
        self.get(f"admin/ledger/accounts/{c.wallet.id}/lines", h).ok().path("data.0.reference", entry.reference)
        (self.get("admin/ledger/entries/" + entry.reference.lower(), h).ok().path("data.type", "deposit")
         .count(2, "data.lines").path("data.lines.0.account", "SYS-SETTLEMENT"))
        self.get("admin/ledger/verify", h).ok().path("data.ok", True)

    def test_compliance_freezes_and_unfreezes_with_a_reason_and_support_can_not(self):
        c = self.customer_with_wallet(1_000)
        wallet = c.wallet
        self.post(f"admin/ledger/accounts/{wallet.id}/freeze", {"reason": "نشاط مشبوه قيد المراجعة"}, self.as_user(self.user_with_role("support"))).forbidden()
        comp = self.user_with_role("compliance")
        h = self.as_user(comp)
        self.post(f"admin/ledger/accounts/{wallet.id}/freeze", {}, h).assert_status(422)
        self.post(f"admin/ledger/accounts/{wallet.id}/freeze", {"reason": "نشاط مشبوه قيد المراجعة"}, h).ok().path("data.status", "frozen")
        self.get("wallet", self.as_user(c)).path("data.status", "frozen")
        with self.assertRaises(DomainError) as e:
            self.deposit(fresh(wallet), 500)
        self.assertEqual(e.exception.code, "account_frozen")
        self.post(f"admin/ledger/accounts/{wallet.id}/unfreeze", {}, h).ok().path("data.status", "active")
        self.assertEqual(list(AuditLog.objects.filter(action__in=["account.frozen", "account.unfrozen"]).order_by("id").values_list("action", flat=True)),
                         ["account.frozen", "account.unfrozen"])
        s = self.system("SYS-SETTLEMENT")
        self.post(f"admin/ledger/accounts/{s.id}/freeze", {"reason": "لا يجوز أبداً"}, h).error(409, "system_account")


class WalletTest(BankTestCase):
    def test_the_wallet_shows_balance_number_level_and_limits(self):
        user = self.customer_with_wallet(25_000_000)
        r = self.get("wallet", self.as_user(user)).ok()
        number = r.json("data.number")
        self.assertTrue(ledger.is_valid_wallet_number(number))
        (r.path("data.number_display", " ".join(number[i:i + 4] for i in range(0, 12, 4))).path("data.balance_minor", 25_000_000)
         .path("data.currency", "SYP").path("data.status", "active").path("data.kyc.level", 1)
         .path("data.kyc.limits.daily_out_minor", cfg("kyc.levels.1.daily_out_minor")).path("data.pin_set", False))

    def test_the_statement_lists_movements_newest_first_with_running_balance(self):
        user, other = self.customer_with_wallet(), self.customer_with_wallet()
        self.deposit(user.wallet, 10_000)
        self.deposit(user.wallet, 5_000)
        ledger.post("transfer", "تحويل اختبار", [debit(user.wallet, 3_000), credit(other.wallet, 3_000)])
        r = self.get("wallet/transactions", self.as_user(user)).ok().path("meta.total", 3)
        data = r.json("data")
        self.assertEqual([d["flow"] for d in data], ["out", "in", "in"])
        self.assertEqual([d["signed_amount_minor"] for d in data], [-3_000, 5_000, 10_000])
        self.assertEqual([d["balance_after_minor"] for d in data], [12_000, 15_000, 10_000])
        self.assertEqual(data[0]["type_label"], "تحويل")
        self.get("wallet/transactions?type=deposit", self.as_user(user)).path("meta.total", 2)
        self.get("wallet/transactions", self.as_user(other)).path("meta.total", 1).path("data.0.flow", "in")

    def test_no_wallet_before_the_number_is_confirmed(self):
        user = self.user_with_role("customer", phone_verified_at=None)
        self.get("wallet", self.as_user(user)).forbidden().path("error.code", "phone_not_verified")
        self.get("wallet").unauthorized()

    def test_staff_get_no_wallet_from_signing_in(self):
        staff = self.user_with_role("compliance", phone_verified_at=None, password="secret123")
        h = self.sign_in(staff, "secret123")
        self.get("wallet", h).not_found().path("error.code", "wallet_not_found")

    def test_opening_a_wallet_twice_returns_the_same_one(self):
        user = self.customer_with_wallet()
        self.assertEqual(ledger.open_wallet(user).id, user.wallet.id)


class TransferTest(BankTestCase):
    def test_preview_masks_the_recipient_and_moves_nothing(self):
        rami = self.with_pin(self.customer_with_wallet(1_000_000, name="رامي حداد"))
        self.customer_with_wallet(0, name="سارة محمود", phone="+963933123456")
        (self.post("transfers/preview", {"to": "0933 123 456", "amount_minor": 250_000}, self.as_user(rami)).ok()
         .path("data.recipient.name", "سارة م.").path("data.fee_minor", 0).path("data.total_minor", 250_000)
         .path("data.balance_after_minor", 750_000).path("data.remaining.daily_out_minor", cfg("kyc.levels.1.daily_out_minor")))
        self.assertEqual(JournalEntry.objects.count(), 1)

    def test_a_transfer_by_phone_needs_the_pin_and_shows_on_both_statements(self):
        rami = self.with_pin(self.customer_with_wallet(1_000_000, name="رامي حداد"))
        sara = self.customer_with_wallet(0, name="سارة محمود", phone="+963933123456")
        self.post("transfers", {"to": "0933123456", "amount_minor": 300_000, "pin": "111222"}, self.money_headers(rami)).error(422, "pin_invalid")
        self.assertEqual(rami.wallet.balance_minor, 1_000_000)
        receipt = (self.post("transfers", {"to": "٠٩٣٣١٢٣٤٥٦", "amount_minor": 300_000, "note": "إيجار", "pin": "246810"}, self.money_headers(rami))
                   .created().path("data.amount_minor", 300_000).path("data.balance_after_minor", 700_000).path("data.to.name", "سارة م."))
        self.assertEqual(sara.wallet.balance_minor, 300_000)
        (self.get("wallet/transactions", self.as_user(sara)).path("data.0.reference", receipt.json("data.reference"))
         .path("data.0.flow", "in").path("data.0.counterparty.name", "رامي ح.").path("data.0.note", "إيجار"))
        self.get("wallet/transactions", self.as_user(rami)).path("data.0.flow", "out").path("data.0.counterparty.name", "سارة م.")
        self.assertTrue(ledger.verify()["ok"])

    def test_retries_with_the_same_key_pay_once_and_the_key_is_required(self):
        rami = self.with_pin(self.customer_with_wallet(1_000_000))
        sara = self.customer_with_wallet()
        body = {"to": sara.wallet.number, "amount_minor": 100_000, "pin": "246810"}
        self.post("transfers", body, self.as_user(rami)).error(400, "idempotency_key_required")
        first = self.post("transfers", body, self.money_headers(rami, "pay-sara-0001")).created()
        again = self.post("transfers", body, self.money_headers(rami, "pay-sara-0001")).created()
        self.assertEqual(first.json("data.reference"), again.json("data.reference"))
        self.assertEqual(sara.wallet.balance_minor, 100_000)
        self.post("transfers", {**body, "amount_minor": 200_000}, self.money_headers(rami, "pay-sara-0001")).error(409, "idempotency_conflict")

    def test_recipient_errors(self):
        rami = self.with_pin(self.customer_with_wallet(1_000_000))
        h = self.as_user(rami)
        number = rami.wallet.number
        typo = number[:-1] + str((int(number[-1]) + 1) % 10)
        self.post("transfers/preview", {"to": typo, "amount_minor": 50_000}, h).path("error.code", "wallet_number_invalid")
        self.post("transfers/preview", {"to": "0944000000", "amount_minor": 50_000}, h).error(404, "recipient_not_found")
        self.post("transfers/preview", {"to": "hello", "amount_minor": 50_000}, h).path("error.code", "recipient_invalid")
        self.post("transfers/preview", {"to": number, "amount_minor": 50_000}, h).path("error.code", "self_transfer")
        self.post("transfers/preview", {"to": rami.phone, "amount_minor": 50}, h).path("error.code", "amount_too_small")

    def test_balance_and_daily_and_monthly_limits_are_enforced(self):
        rami = self.with_pin(self.customer_with_wallet(150_000_000))
        sara = self.customer_with_wallet(0, kyc_level=2)

        def send(amount):
            return self.post("transfers", {"to": sara.phone, "amount_minor": amount, "pin": "246810"}, self.money_headers(rami))
        send(200_000_000).error(422, "insufficient_funds")
        send(30_000_000).created()
        send(25_000_000).error(422, "limit_daily").path("error.details.remaining_minor", 20_000_000)
        send(20_000_000).created()
        travel(86_400)
        send(10_000_000).created()
        self.assertEqual(rami.wallet.balance_minor, 90_000_000)

    def test_the_recipients_level_caps_their_balance(self):
        rami = self.with_pin(self.customer_with_wallet(40_000_000, kyc_level=2))
        sara = self.customer_with_wallet(190_000_000)
        self.post("transfers", {"to": sara.phone, "amount_minor": 20_000_000, "pin": "246810"}, self.money_headers(rami)).error(422, "recipient_limit")
        self.post("transfers", {"to": sara.phone, "amount_minor": 10_000_000, "pin": "246810"}, self.money_headers(rami)).created()

    def test_a_security_hold_or_a_frozen_wallet_stops_sending_but_not_receiving(self):
        from datetime import timedelta
        rami = self.with_pin(self.customer_with_wallet(1_000_000))
        sara = self.with_pin(self.customer_with_wallet(1_000_000))
        rami.security_hold_until = now() + timedelta(hours=5)
        rami.save()
        self.post("transfers", {"to": sara.phone, "amount_minor": 100_000, "pin": "246810"}, self.money_headers(rami)).error(403, "security_hold")
        self.post("transfers", {"to": rami.phone, "amount_minor": 100_000, "pin": "246810"}, self.money_headers(sara)).created()
        w = sara.wallet
        w.status = "frozen"
        w.save()
        self.post("transfers", {"to": rami.phone, "amount_minor": 100_000, "pin": "246810"}, self.money_headers(sara)).error(409, "account_frozen")
        travel(6 * 3600)
        self.post("transfers", {"to": sara.phone, "amount_minor": 100_000, "pin": "246810"}, self.money_headers(rami)).error(409, "recipient_unavailable")

    def test_without_a_pin_nothing_can_be_sent(self):
        rami, sara = self.customer_with_wallet(1_000_000), self.customer_with_wallet()
        self.post("transfers", {"to": sara.phone, "amount_minor": 100_000, "pin": "246810"}, self.money_headers(rami)).error(409, "pin_not_set")
