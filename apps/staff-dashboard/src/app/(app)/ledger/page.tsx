'use client';

import { useQuery } from '@tanstack/react-query';

import { dateTime, syp } from '@/kit/format';
import { Button, Card, DataTable, ErrorBox, Loading, Notice, PageHeader, useApi } from '@/kit/ui';
import type { Verify } from '@/lib/types';

/**
 * The integrity check, run on demand: every balance re-derived from the
 * journal, and debit-normal = credit-normal. Anything listed here is a bug
 * or tampering; nothing is "fixed" automatically.
 */
export default function LedgerPage() {
  const api = useApi();
  const check = useQuery({ queryKey: ['verify'], queryFn: () => api.get<Verify>('admin/ledger/verify'), staleTime: 0 });

  return (
    <>
      <PageHeader
        title="سلامة الدفتر"
        subtitle="يعيد حساب كل رصيد من القيود ويتحقق أن مجموع المدين يساوي مجموع الدائن. يعمل تلقائياً كل ليلة أيضاً."
        actions={<Button variant="secondary" loading={check.isFetching} onClick={() => check.refetch()}>افحص الآن</Button>}
      />
      {check.isPending ? <Loading /> : check.isError ? <ErrorBox error={check.error} retry={() => check.refetch()} /> : (
        <div className="flex flex-col gap-4">
          <Notice tone={check.data.ok ? 'green' : 'red'}>
            {check.data.ok
              ? `الدفتر سليم: ${check.data.accounts} حساباً و${check.data.entries} قيداً، وكل رصيد يطابق قيوده.`
              : 'وُجد خلل. لا تُجرِ أي تصحيح قبل التحقيق، وأبلغ الإدارة فوراً.'}
            {' '}آخر فحص {dateTime(check.data.checked_at)}.
          </Notice>
          <Card title="ميزان المراجعة">
            <DataTable
              rows={check.data.trial_balance}
              rowKey={(t) => t.currency}
              columns={[
                { header: 'العملة', cell: (t) => t.currency },
                { header: 'أرصدة طبيعتها مدينة', cell: (t) => syp(t.debit_normal_minor) },
                { header: 'أرصدة طبيعتها دائنة', cell: (t) => syp(t.credit_normal_minor) },
                { header: 'متوازن', cell: (t) => (t.balanced ? '✓ نعم' : '✗ لا') },
              ]}
            />
          </Card>
          {check.data.mismatched_accounts.length > 0 && (
            <Card title="حسابات لا يطابق رصيدها قيودها">
              <DataTable
                rows={check.data.mismatched_accounts}
                rowKey={(m) => m.number}
                columns={[
                  { header: 'الحساب', cell: (m) => <span dir="ltr">{m.number}</span> },
                  { header: 'المخزَّن', cell: (m) => syp(m.stored_minor) },
                  { header: 'من القيود', cell: (m) => syp(m.computed_minor) },
                ]}
              />
            </Card>
          )}
          {check.data.unbalanced_entries.length > 0 && (
            <Card title="قيود غير متوازنة"><p dir="ltr">{check.data.unbalanced_entries.join(', ')}</p></Card>
          )}
        </div>
      )}
    </>
  );
}
