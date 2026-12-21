import shutil
import tempfile
from pathlib import Path

from django.test import override_settings

from bank import ledger, seed
from bank.models import BillPayment, JournalEntry, KycSubmission, LedgerRequest, MerchantApiKey, User
from bank.tests.base import BankTestCase


class DemoDataTest(BankTestCase):
    def setUp(self):
        super().setUp()
        storage = Path(tempfile.mkdtemp())  # the demo KYC pictures
        o = override_settings(KYC_STORAGE=storage)
        o.enable()
        self.addCleanup(o.disable)
        self.addCleanup(shutil.rmtree, storage, True)

    def test_the_demo_bank_is_fictional_balanced_and_safe_to_seed_twice(self):
        seed.demo()
        snapshot = [User.objects.count(), JournalEntry.objects.count()]
        seed.demo()
        self.assertEqual(snapshot, [User.objects.count(), JournalEntry.objects.count()])
        for user in User.objects.all():
            self.assertTrue(user.phone.startswith("+963999"))
            self.assertIn("تجريبي", user.name)

        rami = User.objects.get(phone="+963999000011")
        self.assertEqual(rami.wallet.balance_minor, 77_500_000 - self.system("SYS-BILLERS-PAYABLE").balance_minor)
        self.assertTrue(BillPayment.objects.filter(user_id=rami.id, status="paid").exists())
        self.assertTrue(rami.has_pin())
        self.assertIsNone(User.objects.get(phone="+963999000014").wallet)
        self.assertIsNone(User.objects.get(phone="+963999000002").wallet)

        self.assertTrue(ledger.verify()["ok"])
        self.assertEqual(self.system("SYS-SETTLEMENT").balance_minor, 695_000_000)
        agent = User.objects.get(phone="+963999000021")
        self.assertEqual(agent.agent_wallet.balance_minor, 500_000_000)
        self.assertTrue(LedgerRequest.objects.filter(type="agent_float", status="approved").exists())
        self.assertTrue(KycSubmission.objects.filter(status="pending").exists())

    def test_the_public_demo_seeds_the_fixed_partner_keys_so_a_reset_keeps_them_working(self):
        self.set_cfg("demo_partners.market.key", "tbk_demomarket0000001.market-secret-for-the-test")
        self.set_cfg("demo_partners.market.webhook_secret", "whsec_market_test")
        self.set_cfg("demo_partners.market.webhook_url", "http://market-api/api/v1/payments/teryaq-bank/webhook")
        seed.demo()
        seed.demo()
        self.assertEqual(MerchantApiKey.objects.count(), 1)
        self.get("merchant-api/payments", {"Authorization": "Bearer tbk_demomarket0000001.market-secret-for-the-test"}).ok()
        self.get("merchant-api/payments", {"Authorization": "Bearer tbk_demomarket0000001.wrong"}).unauthorized()
