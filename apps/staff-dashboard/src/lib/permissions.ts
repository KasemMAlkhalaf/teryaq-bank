/**
 * The bank's role → permission map (backend app/Modules/Identity/Permissions.php),
 * used ONLY to decide which menu items and buttons to show. The API checks
 * every request; keep the two in step.
 */
export const PERMISSIONS = {
  usersView: 'users.view',
  usersManage: 'users.manage',
  kycReview: 'kyc.review',
  ledgerView: 'ledger.view',
  accountsFreeze: 'accounts.freeze',
  ledgerAdjust: 'ledger.adjust',
  ledgerApprove: 'ledger.approve',
  agentsManage: 'agents.manage',
  merchantsReview: 'merchants.review',
  amlReview: 'aml.review',
  settingsManage: 'settings.manage',
  auditView: 'audit.view',
  supportHandle: 'support.handle',
} as const;

export type Permission = (typeof PERMISSIONS)[keyof typeof PERMISSIONS];

const P = PERMISSIONS;
const ALL = Object.values(P) as Permission[];

const BY_ROLE: Record<string, Permission[]> = {
  support: [P.usersView, P.ledgerView, P.supportHandle],
  compliance: [P.usersView, P.ledgerView, P.kycReview, P.amlReview, P.merchantsReview, P.accountsFreeze, P.auditView],
  finance: [P.usersView, P.ledgerView, P.ledgerAdjust, P.ledgerApprove, P.agentsManage, P.auditView],
  admin: ALL.filter((p) => p !== P.settingsManage),
  super_admin: ALL,
};

export function permissionsFor(roles: string[] | undefined): Set<Permission> {
  return new Set((roles ?? []).flatMap((r) => BY_ROLE[r] ?? []));
}

export const ROLE_LABELS: Record<string, string> = {
  customer: 'عميل',
  agent: 'وكيل',
  support: 'خدمة العملاء',
  compliance: 'الامتثال',
  finance: 'المالية',
  admin: 'مدير',
  super_admin: 'مدير عام',
};
