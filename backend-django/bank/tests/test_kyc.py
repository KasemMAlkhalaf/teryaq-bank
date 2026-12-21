import shutil
import tempfile
from datetime import timedelta
from pathlib import Path

from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import override_settings

from bank.conf import cfg
from bank.models import AuditLog, KycDocument, User
from bank.shared.clock import now
from bank.tests.base import BankTestCase

JPEG = b"\xff\xd8\xff\xe0\x00\x10JFIF\x00" + b"\x00" * 600
PNG = b"\x89PNG\r\n\x1a\n" + b"\x00" * 600


def image(name):
    return SimpleUploadedFile(name, PNG if name.endswith(".png") else JPEG)


class KycTest(BankTestCase):
    def setUp(self):
        super().setUp()
        self.storage = Path(tempfile.mkdtemp())
        o = override_settings(KYC_STORAGE=self.storage)
        o.enable()
        self.addCleanup(o.disable)
        self.addCleanup(shutil.rmtree, self.storage, True)

    def submit(self, user, drop=(), **over):
        data = {"id_type": "national_id", "id_number": "01020304050", "full_name": "سارة محمود الأحمد", "birth_date": "1994-03-01"}
        files = {"front": image("front.jpg"), "back": image("back.jpg"), "selfie": image("selfie.png")}
        for k, v in over.items():
            (files if k in files else data)[k] = v
        for k in drop:
            files.pop(k, None)
            data.pop(k, None)
        return self.post("kyc", data, self.as_user(user), files=files)

    def test_a_customer_submits_documents_that_stay_private(self):
        sara = self.customer_with_wallet()
        self.submit(sara, drop=("back",)).assert_status(422).path("error.details.back.0", "أرفق صورة ظهر البطاقة الشخصية.")
        self.submit(sara, birth_date=(now() - timedelta(days=365 * 17)).date().isoformat()).assert_status(422)
        self.submit(sara, front=SimpleUploadedFile("front.jpg", b"<?php echo 1;")).assert_status(422)
        self.submit(sara).created().path("data.status", "pending")
        self.submit(sara).error(409, "kyc_pending")

        docs = list(KycDocument.objects.all())
        self.assertEqual(len(docs), 3)
        for doc in docs:
            self.assertTrue((self.storage / doc.path).exists())
            self.assertTrue(doc.path.startswith(f"kyc/{sara.id}/"))
            self.assertNotIn("front", Path(doc.path).name)
        self.assertNotIn("01020304050", str(self.sql("select id_number from kyc_submissions")[0][0]))
        self.get("kyc", self.as_user(sara)).path("data.submission.status", "pending").path("data.level", 1)

    def test_compliance_reviews_views_are_audited_and_approval_raises_the_level(self):
        sara = self.customer_with_wallet()
        self.submit(sara).created()
        compliance = self.user_with_role("compliance")
        h = self.as_user(compliance)
        self.get("admin/kyc", self.as_user(sara)).forbidden()
        self.get("admin/kyc", self.as_user(self.user_with_role("support"))).forbidden()

        lst = self.get("admin/kyc", h).ok().path("meta.total", 1)
        self.assertEqual(lst.json("data.0.id_number"), "•••••••4050")
        sid = lst.json("data.0.id")
        detail = self.get(f"admin/kyc/{sid}", h).ok().path("data.id_number", "01020304050")
        doc = detail.json("data.documents.0.id")
        f = self.get(f"admin/kyc/{sid}/documents/{doc}", h).ok()
        self.assertEqual(f.r["Cache-Control"], "no-store, private")
        self.assertEqual(list(AuditLog.objects.filter(actor_id=compliance.id).order_by("id").values_list("action", flat=True)),
                         ["kyc.submission_viewed", "kyc.document_viewed"])

        self.post(f"admin/kyc/{sid}/approve", {}, h).ok().path("data.status", "approved")
        self.assertEqual(User.objects.get(pk=sara.pk).kyc_level, 2)
        self.get("wallet", self.as_user(sara)).path("data.kyc.limits.daily_out_minor", cfg("kyc.levels.2.daily_out_minor"))

    def test_one_identity_backs_one_account_and_rejection_gives_a_reason(self):
        sara, copy = self.customer_with_wallet(), self.customer_with_wallet()
        compliance = self.as_user(self.user_with_role("compliance"))
        self.submit(sara).created()
        self.submit(copy, id_number="0102 0304 050").assert_status(422)
        self.submit(copy).created()
        first, second = self.get("admin/kyc", compliance).json("data")
        self.post(f"admin/kyc/{first['id']}/approve", {}, compliance).ok()
        self.post(f"admin/kyc/{second['id']}/approve", {}, compliance).error(409, "identity_in_use")
        self.post(f"admin/kyc/{second['id']}/reject", {"reason": "الوثيقة مسجّلة لعميل آخر"}, compliance).ok().path("data.status", "rejected")
        self.get("kyc", self.as_user(copy)).path("data.submission.rejection_reason", "الوثيقة مسجّلة لعميل آخر")
        self.assertEqual(User.objects.get(pk=copy.pk).kyc_level, 1)
