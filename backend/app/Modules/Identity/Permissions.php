<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Enums\RoleName;

/**
 * The permission catalogue and which role gets what. The seeder syncs the
 * database to this list, so adding a permission is a code change + reseed.
 * super_admin passes every check without being listed.
 */
final class Permissions
{
    public const USERS_VIEW = 'users.view';

    public const USERS_MANAGE = 'users.manage';

    /** Review identity documents and set KYC levels (Phase 2). */
    public const KYC_REVIEW = 'kyc.review';

    /** Read ledger accounts, entries and the integrity check. */
    public const LEDGER_VIEW = 'ledger.view';

    /** Freeze and unfreeze accounts. */
    public const ACCOUNTS_FREEZE = 'accounts.freeze';

    /** Request ledger corrections (approved by a second person, Phase 2). */
    public const LEDGER_ADJUST = 'ledger.adjust';

    /** Approve someone else's ledger request (two-person rule). */
    public const LEDGER_APPROVE = 'ledger.approve';

    /** Register agents and see the agent network. */
    public const AGENTS_MANAGE = 'agents.manage';

    /** Cash-in and cash-out at an agent point. */
    public const AGENT_PORTAL = 'agent.portal';

    /** Approve, suspend and set the fee of merchants. */
    public const MERCHANTS_REVIEW = 'merchants.review';

    public const AML_REVIEW = 'aml.review';

    public const SETTINGS_MANAGE = 'settings.manage';

    public const AUDIT_VIEW = 'audit.view';

    public const SUPPORT_HANDLE = 'support.handle';

    /** @return array<string, string> name => Arabic label */
    public static function all(): array
    {
        return [
            self::USERS_VIEW => 'عرض العملاء',
            self::USERS_MANAGE => 'إدارة المستخدمين وإيقافهم',
            self::KYC_REVIEW => 'مراجعة وثائق الهوية ومستويات التوثيق',
            self::LEDGER_VIEW => 'عرض الحسابات والقيود',
            self::ACCOUNTS_FREEZE => 'تجميد الحسابات وفكّ تجميدها',
            self::LEDGER_ADJUST => 'طلب قيود التصحيح وتمويل الوكلاء',
            self::LEDGER_APPROVE => 'اعتماد طلبات الآخرين على الدفتر',
            self::AGENTS_MANAGE => 'إدارة شبكة الوكلاء',
            self::AGENT_PORTAL => 'الإيداع والسحب النقدي كوكيل',
            self::MERCHANTS_REVIEW => 'مراجعة التجار وتحديد رسومهم',
            self::AML_REVIEW => 'مراجعة تنبيهات مكافحة غسل الأموال',
            self::SETTINGS_MANAGE => 'إعدادات البنك',
            self::AUDIT_VIEW => 'سجل العمليات',
            self::SUPPORT_HANDLE => 'خدمة العملاء',
        ];
    }

    /** @return array<string, array<int, string>> role => permissions */
    public static function byRole(): array
    {
        return [
            RoleName::Customer->value => [],
            RoleName::Agent->value => [self::AGENT_PORTAL],
            RoleName::Support->value => [self::USERS_VIEW, self::LEDGER_VIEW, self::SUPPORT_HANDLE],
            RoleName::Compliance->value => [self::USERS_VIEW, self::LEDGER_VIEW, self::KYC_REVIEW, self::AML_REVIEW, self::MERCHANTS_REVIEW, self::ACCOUNTS_FREEZE, self::AUDIT_VIEW],
            RoleName::Finance->value => [self::USERS_VIEW, self::LEDGER_VIEW, self::LEDGER_ADJUST, self::LEDGER_APPROVE, self::AGENTS_MANAGE, self::AUDIT_VIEW],
            RoleName::Admin->value => array_values(array_diff(array_keys(self::all()), [self::SETTINGS_MANAGE, self::AGENT_PORTAL])),
            RoleName::SuperAdmin->value => [],
        ];
    }

    /** @return array<string, array{0: string, 1: string}> role => [ar, en] */
    public static function roleLabels(): array
    {
        return [
            RoleName::Customer->value => ['عميل', 'Customer'],
            RoleName::Agent->value => ['وكيل', 'Agent'],
            RoleName::Support->value => ['خدمة العملاء', 'Support'],
            RoleName::Compliance->value => ['الامتثال', 'Compliance'],
            RoleName::Finance->value => ['المالية', 'Finance'],
            RoleName::Admin->value => ['مدير', 'Administrator'],
            RoleName::SuperAdmin->value => ['مدير عام', 'Super administrator'],
        ];
    }
}
