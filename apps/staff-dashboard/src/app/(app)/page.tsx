'use client';

import { useQuery } from '@tanstack/react-query';
import Link from 'next/link';

import { dateTime, syp } from '@/kit/format';
import { useSession } from '@/kit/shell';
import { Card, DataTable, ErrorBox, Loading, Notice, PageHeader, Stat, useApi } from '@/kit/ui';
import type { Overview } from '@/lib/types';

const QUEUES: { key: keyof Overview['queues']; label: string; href: string }[] = [
  { key: 'kyc_pending', label: 'طلبات توثيق بانتظار المراجعة', href: '/kyc' },
  { key: 'aml_open', label: 'تنبيهات غسل أموال مفتوحة', href: '/aml' },
  { key: 'merchants_pending', label: 'طلبات تجار جديدة', href: '/merchants' },
  { key: 'ledger_requests_pending', label: 'طلبات على الدفتر بانتظار شخص ثانٍ', href: '/requests' },
  { key: 'cash_outs_pending', label: 'سحوبات نقدية بانتظار الوكيل', href: '/accounts?type=system' },
  { key: 'bills_processing', label: 'دفعات فواتير بانتظار ردّ الجهة', href: '/bills' },
];

const TYPE_LABELS: Record<string, string> = {
  deposit: 'إيداعات', withdrawal: 'سحوبات', transfer: 'تحويلات', payment: 'مدفوعات للتجار', refund: 'مستردات', fee: 'رسوم', adjustment: 'تصحيحات', reversal: 'عكس عمليات',
};

export default function HomePage() {
  const api = useApi();
  const session = useSession();
  const overview = useQuery({ queryKey: ['overview'], queryFn: () => api.get<Overview>('admin/overview') });

  if (overview.isPending) return <Loading />;
  if (overview.isError) return <ErrorBox error={overview.error} retry={() => overview.refetch()} />;
  const o = overview.data;
  const queues = QUEUES.filter((q) => o.queues[q.key] !== undefined);

  return (
    <>
      <PageHeader title={`أهلاً ${session.data?.name.split(' ')[0] ?? ''}`} subtitle="ما ينتظرك اليوم، وأين المال الآن." />

      {o.ledger && !o.ledger.ok && (
        <div className="mb-4">
          <Notice tone="red">
            فحص الدفتر وجد خللاً. أوقف أي تصحيح يدوي وراجع <Link href="/ledger" className="underline">سلامة الدفتر</Link> فوراً.
          </Notice>
        </div>
      )}

      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        {queues.map((q) => (
          <Link key={q.key} href={q.href} className="block">
            <Stat label={q.label} value={o.queues[q.key]} tone={(o.queues[q.key] ?? 0) > 0 ? 'warn' : undefined} hint={(o.queues[q.key] ?? 0) > 0 ? 'افتح القائمة' : 'لا شيء ينتظر'} />
          </Link>
        ))}
        <Stat label="العملاء" value={o.customers.count.toLocaleString('en-US')} />
      </div>

      {o.money && (
        <>
          <h2 className="mt-8 mb-3 text-lg font-extrabold">أين المال</h2>
          <div className="grid gap-3 sm:grid-cols-3">
            <Stat label={`محافظ العملاء (${o.money.customer_wallets.count})`} value={syp(o.money.customer_wallets.balance_minor)} />
            <Stat label={`أرصدة التجار (${o.money.merchant_wallets.count})`} value={syp(o.money.merchant_wallets.balance_minor)} />
            <Stat label={`أرصدة الوكلاء (${o.money.agent_floats.count})`} value={syp(o.money.agent_floats.balance_minor)} />
          </div>
          <div className="mt-4 grid gap-4 2xl:grid-cols-2">
            <Card title="حسابات البنك الداخلية">
              <DataTable
                rows={o.money.system}
                rowKey={(a) => a.id}
                columns={[
                  { header: 'الحساب', cell: (a) => <Link href={`/accounts/${a.id}`} className="font-semibold text-primary">{a.name}</Link> },
                  { header: 'الرمز', cell: (a) => <span dir="ltr" className="text-muted">{a.number}</span> },
                  { header: 'الرصيد', cell: (a) => <span className="font-bold">{syp(a.balance_minor)}</span> },
                ]}
              />
            </Card>
            <Card title="حركة اليوم (بتوقيت دمشق)">
              <DataTable
                rows={o.money.today}
                rowKey={(t) => t.type}
                empty="لا حركة اليوم بعد."
                columns={[
                  { header: 'النوع', cell: (t) => TYPE_LABELS[t.type] ?? t.type },
                  { header: 'العدد', cell: (t) => t.entries },
                  { header: 'الحجم', cell: (t) => syp(t.volume_minor) },
                ]}
              />
            </Card>
          </div>
          {o.ledger && (
            <p className="mt-4 text-sm text-muted">
              {o.ledger.ok ? '✓ الدفتر متوازن' : '✗ الدفتر غير متوازن'} · {o.ledger.entries.toLocaleString('en-US')} قيداً · آخر فحص {dateTime(o.ledger.checked_at)}
            </p>
          )}
        </>
      )}
    </>
  );
}
