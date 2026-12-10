'use client';

import { useQuery } from '@tanstack/react-query';
import type { ReactNode } from 'react';

import { Shell, useSession, type NavItem } from '@/kit/shell';
import { useApi } from '@/kit/ui';
import { permissionsFor, PERMISSIONS as P, type Permission } from '@/lib/permissions';
import type { Overview } from '@/lib/types';

/** The menu follows the staff member's role; the API enforces it regardless. */
export default function AppLayout({ children }: { children: ReactNode }) {
  const api = useApi();
  const session = useSession();
  const perms = permissionsFor(session.data?.roles);
  const overview = useQuery({
    queryKey: ['overview'],
    queryFn: () => api.get<Overview>('admin/overview'),
    enabled: !!session.data,
    refetchInterval: 60_000,
  });
  const q = overview.data?.queues ?? {};

  const items: (NavItem & { need: Permission })[] = [
    { href: '/', label: 'الرئيسية', need: P.usersView },
    { href: '/customers', label: 'العملاء', need: P.usersView, group: 'العملاء' },
    { href: '/kyc', label: 'توثيق الهوية', badge: q.kyc_pending, need: P.kycReview, group: 'العملاء' },
    { href: '/aml', label: 'تنبيهات غسل الأموال', badge: q.aml_open, need: P.amlReview, group: 'العملاء' },
    { href: '/merchants', label: 'التجار', badge: q.merchants_pending, need: P.merchantsReview, group: 'الشبكة' },
    { href: '/agents', label: 'الوكلاء', need: P.agentsManage, group: 'الشبكة' },
    { href: '/accounts', label: 'الحسابات والقيود', need: P.ledgerView, group: 'الدفتر' },
    { href: '/requests', label: 'طلبات الاعتماد', badge: q.ledger_requests_pending, need: P.ledgerView, group: 'الدفتر' },
    { href: '/bills', label: 'دفعات الفواتير', badge: q.bills_processing, need: P.ledgerView, group: 'الدفتر' },
    { href: '/ledger', label: 'سلامة الدفتر', need: P.ledgerView, group: 'الدفتر' },
    { href: '/audit', label: 'سجل العمليات', need: P.auditView, group: 'الرقابة' },
  ];

  return <Shell nav={items.filter((i) => perms.has(i.need))}>{children}</Shell>;
}
