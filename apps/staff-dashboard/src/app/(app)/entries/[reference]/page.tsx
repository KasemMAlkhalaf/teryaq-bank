'use client';

import { useQuery } from '@tanstack/react-query';
import Link from 'next/link';
import { useParams } from 'next/navigation';

import { dateTime, syp, walletNumber } from '@/kit/format';
import { ButtonLink, Card, DataTable, ErrorBox, Loading, Notice, PageHeader, useApi } from '@/kit/ui';
import { useCan } from '@/lib/can';
import { PERMISSIONS as P } from '@/lib/permissions';
import type { Entry } from '@/lib/types';

/** One journal entry: its debits and credits (they always balance). */
export default function EntryPage() {
  const { reference } = useParams<{ reference: string }>();
  const api = useApi();
  const can = useCan();
  const entry = useQuery({ queryKey: ['entry', reference], queryFn: () => api.get<Entry>(`admin/ledger/entries/${reference}`) });

  if (entry.isPending) return <Loading />;
  if (entry.isError) return <ErrorBox error={entry.error} />;
  const e = entry.data;
  const debits = e.lines.filter((l) => l.direction === 'debit').reduce((s, l) => s + l.amount_minor, 0);

  return (
    <>
      <PageHeader
        title={<span dir="ltr">{e.reference}</span>}
        subtitle={<>{e.type_label} · {dateTime(e.posted_at)}{e.created_by ? ` · ${e.created_by.name}` : ''}</>}
        actions={can(P.ledgerAdjust) && !e.reversed_by && e.type !== 'reversal' && <ButtonLink href={`/requests?reverse=${e.reference}`} variant="secondary">طلب عكس العملية</ButtonLink>}
      />
      <div className="flex flex-col gap-4">
        {e.reverses && <Notice>هذه العملية تعكس <Link href={`/entries/${e.reverses}`} className="underline" dir="ltr">{e.reverses}</Link>.</Notice>}
        {e.reversed_by && <Notice tone="red">عُكست هذه العملية بالقيد <Link href={`/entries/${e.reversed_by}`} className="underline" dir="ltr">{e.reversed_by}</Link>.</Notice>}
        <Card title={e.description}>
          <DataTable
            rows={e.lines}
            rowKey={(l) => `${l.account}-${l.direction}`}
            columns={[
              { header: 'الحساب', cell: (l) => <><span dir="ltr" className="font-semibold">{walletNumber(l.account)}</span>{l.account_name && <span className="text-muted"> · {l.account_name}</span>}</> },
              { header: 'مدين', cell: (l) => l.direction === 'debit' ? syp(l.amount_minor) : '' },
              { header: 'دائن', cell: (l) => l.direction === 'credit' ? syp(l.amount_minor) : '' },
              { header: 'رصيد الحساب بعدها', cell: (l) => syp(l.balance_after_minor) },
            ]}
          />
          <p className="mt-3 text-sm text-muted">مجموع المدين = مجموع الدائن = {syp(debits)}</p>
        </Card>
        {e.metadata && Object.keys(e.metadata).length > 0 && (
          <Card title="تفاصيل إضافية">
            <pre dir="ltr" className="overflow-x-auto rounded-xl bg-background p-3 text-xs">{JSON.stringify(e.metadata, null, 2)}</pre>
          </Card>
        )}
      </div>
    </>
  );
}
