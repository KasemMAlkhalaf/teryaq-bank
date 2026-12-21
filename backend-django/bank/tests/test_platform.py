from unittest import mock

from bank import health, seed
from bank.models import AuditLog, PermissionRole, Role
from bank.shared import audit
from bank.tests.base import BankTestCase


class HealthTest(BankTestCase):
    def test_everything_up(self):
        (self.get("health").ok().path("data.status", "ok").path("data.service", "teryaq-bank-api")
         .path("data.checks.database.status", "up").path("data.checks.redis.status", "up"))

    def test_a_dependency_down_gives_503_without_leaking_details(self):
        with mock.patch.object(health, "_redis", side_effect=RuntimeError("boom: internal host redis-7")):
            r = self.get("health").assert_status(503).path("data.status", "degraded").path("data.checks.redis.status", "down")
        self.assertNotIn(b"redis-7", r.content)


class AuditLogTest(BankTestCase):
    def test_entries_are_append_only_even_for_raw_sql(self):
        user = self.user_with_role("customer")
        entry = audit.record("test.action", user, {"x": 1}, user)
        self.assert_db_rejects(lambda: self.sql("UPDATE audit_logs SET action = 'forged' WHERE id = %s", [entry.id]))
        self.assert_db_rejects(lambda: self.sql("DELETE FROM audit_logs WHERE id = %s", [entry.id]))
        self.assertEqual(AuditLog.objects.get(pk=entry.id).action, "test.action")
        entry.action = "forged"
        with self.assertRaises(RuntimeError):
            entry.save()

    def test_secrets_are_redacted_before_writing(self):
        entry = audit.record("test.action", None, {"password": "secret123", "nested": {"token": "abc", "code": "123456", "kept": "ok"}})
        self.assertEqual(entry.properties["password"], "[محذوف]")
        self.assertEqual(entry.properties["nested"]["token"], "[محذوف]")
        self.assertEqual(entry.properties["nested"]["code"], "[محذوف]")
        self.assertEqual(entry.properties["nested"]["kept"], "ok")
        self.assertNotIn("secret123", self.sql("SELECT properties::text FROM audit_logs")[0][0])

    def test_the_audit_log_is_readable_with_audit_view_and_filterable(self):
        admin = self.user_with_role("admin")
        audit.record("account.frozen", None, {}, admin)
        audit.record("account.unfrozen", None, {}, admin)
        audit.record("store.created", None, {}, admin)
        self.get("admin/audit-logs", self.as_user(self.user_with_role("support"))).forbidden()
        (self.get("admin/audit-logs?action=account.", self.as_user(admin)).ok().count(2)
         .path("data.0.action", "account.unfrozen").path("data.0.actor.id", admin.id))
        self.get("admin/audit-logs?action=store.created", self.as_user(admin)).ok().count(1)


class AdminOverviewTest(BankTestCase):
    def test_each_role_sees_only_its_own_queues_and_customers_see_nothing(self):
        self.customer_with_wallet(5_000_000)
        self.get("admin/overview", self.as_user(self.customer_with_wallet())).forbidden()
        support = self.get("admin/overview", self.as_user(self.user_with_role("support"))).ok()
        self.assertEqual(list(support.json("data.queues")), ["ledger_requests_pending", "cash_outs_pending", "bills_processing"])
        support.path("data.money.customer_wallets.balance_minor", 5_000_000).path("data.ledger.ok", True).path("data.customers.count", 2)
        compliance = self.get("admin/overview", self.as_user(self.user_with_role("compliance"))).ok()
        self.assertEqual(list(compliance.json("data.queues")),
                         ["kyc_pending", "aml_open", "merchants_pending", "ledger_requests_pending", "cash_outs_pending", "bills_processing"])
        self.assertEqual(compliance.json("data.money.today.0.type"), "deposit")
        self.assertEqual(len(compliance.json("data.money.system")), 6)


class RbacTest(BankTestCase):
    def test_admin_endpoints_need_a_token(self):
        self.get("admin/roles").unauthorized().path("error.code", "unauthenticated")

    def test_permissions_are_enforced_on_the_server(self):
        self.get("admin/roles", self.as_user(self.user_with_role("customer"))).forbidden().path("error.code", "forbidden")
        for role in ["support", "compliance", "finance", "admin", "super_admin"]:
            r = self.get("admin/roles", self.as_user(self.user_with_role(role))).ok()
            self.assertIn("compliance", [x["name"] for x in r.json("data")])

    def test_role_permissions_follow_the_catalogue(self):
        admin, support, sup = self.user_with_role("admin"), self.user_with_role("support"), self.user_with_role("super_admin")
        comp, fin = self.user_with_role("compliance"), self.user_with_role("finance")
        self.assertTrue(admin.has_permission("accounts.freeze"))
        self.assertFalse(admin.has_permission("settings.manage"))
        self.assertTrue(support.has_permission("ledger.view"))
        self.assertFalse(support.has_permission("accounts.freeze"))
        self.assertTrue(comp.has_permission("accounts.freeze"))
        self.assertFalse(comp.has_permission("ledger.adjust"))
        self.assertTrue(fin.has_permission("ledger.adjust"))
        self.assertFalse(fin.has_permission("accounts.freeze"))
        self.assertTrue(sup.has_permission("settings.manage"))
        self.assertTrue(sup.has_permission("anything.at.all"))

    def test_the_permission_seeder_is_idempotent(self):
        def snapshot():
            return {r.name: sorted(PermissionRole.objects.filter(role_id=r.id).values_list("permission__name", flat=True)) for r in Role.objects.all()}
        before = snapshot()
        seed.roles_and_permissions()
        self.assertEqual(snapshot(), before)
        self.assertEqual(Role.objects.count(), 7)


class AdminUsersTest(BankTestCase):
    def test_staff_can_search_users_by_any_phone_format(self):
        support = self.user_with_role("support")
        target = self.user_with_role("customer", name="سارة", phone="+963933123456")
        self.user_with_role("customer", name="خالد")
        self.get("admin/users?search=0933123456", self.as_user(support)).ok().count(1).path("data.0.name", "سارة").path("meta.total", 1)
        self.get("admin/users?search=خالد&role=customer", self.as_user(support)).ok().count(1)
        self.post(f"admin/users/{target.id}/suspend", {"reason": "اختبار"}, self.as_user(support)).forbidden()

    def test_an_admin_suspends_a_customer_who_is_signed_out_everywhere(self):
        admin, customer = self.user_with_role("admin"), self.user_with_role("customer")
        token = self.as_user(customer)
        self.post(f"admin/users/{customer.id}/suspend", {"reason": "احتيال مشتبه"}, self.as_user(admin)).ok().path("data.status", "suspended")
        self.get("auth/me", token).unauthorized()
        entry = AuditLog.objects.get(action="user.suspended")
        self.assertEqual(entry.actor_id, admin.id)
        self.assertEqual(entry.subject_id, customer.id)
        self.assertEqual(entry.properties["reason"], "احتيال مشتبه")
        self.post(f"admin/users/{customer.id}/unsuspend", {}, self.as_user(admin)).ok().path("data.status", "active")

    def test_staff_only_act_on_people_below_them_and_never_on_themselves(self):
        admin, other, sup = self.user_with_role("admin"), self.user_with_role("admin"), self.user_with_role("super_admin")
        self.post(f"admin/users/{other.id}/suspend", {"reason": "خلاف"}, self.as_user(admin)).forbidden()
        self.post(f"admin/users/{sup.id}/suspend", {"reason": "خلاف"}, self.as_user(admin)).forbidden()
        self.post(f"admin/users/{admin.id}/suspend", {"reason": "خطأ"}, self.as_user(admin)).error(422, "cannot_target_self")
        self.post(f"admin/users/{other.id}/suspend", {"reason": "قرار الإدارة"}, self.as_user(sup)).ok()

    def test_role_grants_follow_rank_and_system_roles_stay_automatic(self):
        admin, sup, user = self.user_with_role("admin"), self.user_with_role("super_admin"), self.user_with_role("customer")
        self.post(f"admin/users/{user.id}/roles", {"role": "support"}, self.as_user(admin)).ok().path("data.roles", ["customer", "support"])
        self.post(f"admin/users/{user.id}/roles", {"role": "admin"}, self.as_user(admin)).forbidden()
        self.post(f"admin/users/{user.id}/roles", {"role": "customer"}, self.as_user(sup)).error(422, "role_not_assignable")
        self.post(f"admin/users/{user.id}/roles", {"role": "admin"}, self.as_user(sup)).ok()
        self.delete(f"admin/users/{user.id}/roles/support", {}, self.as_user(admin)).forbidden()
        self.delete(f"admin/users/{user.id}/roles/admin", {}, self.as_user(sup)).ok()
        self.assertEqual(list(AuditLog.objects.order_by("id").values_list("action", flat=True)),
                         ["user.role_granted", "user.role_granted", "user.role_revoked"])
