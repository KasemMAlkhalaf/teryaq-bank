'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import Link from 'next/link';
import { useParams } from 'next/navigation';
import { useState } from 'react';

import { dateTime, phone, syp, walletNumber } from '@/kit/format';
import { Button, Card, DataTable, ErrorBox, Loading, Notice, PageHeader, Pagination, ReasonDialog, StatusBadge, useApi, useToast } from '@/kit/ui';
import { useCan } from '@/lib/can';
import { PERMISSIONS as P } from '@/lib/permissions';
import type { Account, Line } from '@/lib/types';

/** One account and its statement. Opening a customer's account is audited by the API. */
export default function AccountPage() {
  const { id } = useParams<{ id: string }>();
  const api = useApi();
  const can = useCan();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [page, setPage] = useState(1);
  const [freeze, setFreeze] = useState(false);
  const account = useQuery({ queryKey: ['account', id], queryFn: () => api.get<Account>(`admin/ledger/accounts/${id}`) });
  const lines = useQuery({ queryKey: ['account-lines', id, page], queryFn: () => api.page<Line>(`admin/ledger/accounts/${id}/lines`, { page, per_page: 25 }) });

  if (account.isPending) return <Loading />;
  if (account.isError) return <ErrorBox error={account.error} retry={() => account.refetch()} />;
  const a = account.data;
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['account', id] });

  return (
    <>
      <PageHeader
        title={<span dir="ltr">{walletNumber(a.number)}</span>}
        subtitle={<>{a.type_label}{a.name ? ` · ${a.name}` : ''} · <StatusBadge status={a.status} label={a.status_label} /></>}
        actions={can(P.accountsFreeze) && a.type !== 'system' && (a.status === 'active'
          ? <Button variant="danger" onClick={() => setFreeze(true)}>تجميد</Button>
          : a.status === 'frozen' && <Button onClick={async () => { await api.post(`admin/ledger/accounts/${a.id}/unfreeze`); toast('فُكّ التجميد'); refresh(); }}>فكّ التجميد</Button>)}
      />
      <div className="flex flex-col gap-4">
        {a.status === 'frozen' && <Notice tone="red">مجمّد منذ {dateTime(a.frozen_at)}: {a.frozen_reason}. لا يقبل أي عملية دخولاً أو خروجاً.</Notice>}
        <div className="grid gap-4 sm:grid-cols-3">
          <Card title="الرصيد"><p className="text-2xl font-extrabold">{syp(a.balance_minor)}</p><p className="text-xs text-muted">الطبيعة: {a.normal_side === 'credit' ? 'دائن (التزام على البنك)' : 'مدين (أصل للبنك)'}</p></Card>
          {a.owner && (
            <Card title="المالك">
              <Link href={`/customers/${a.owner.id}`} className="font-semibold text-primary">{a.owner.name}</Link>
              <p dir="ltr" className="text-end text-sm text-muted">{phone(a.owner.phone)}</p>
              <p className="text-xs text-muted">مستوى التوثيق {a.owner.kyc_level}</p>
            </Card>
          )}
          <Card title="فُتح">{dateTime(a.opened_at)}</Card>
        </div>
        <Card title="كشف الحساب">
          {lines.isPending ? <Loading /> : lines.isError ? <ErrorBox error={lines.error} /> : (
            <>
              <DataTable
                rows={lines.data.data}
                rowKey={(l) => l.id}
                empty="لا حركات."
                columns={[
                  { header: 'التاريخ', cell: (l) => <span className="whitespace-nowrap">{dateTime(l.posted_at)}</span> },
                  { header: 'العملية', cell: (l) => <>{l.type_label}{l.counterparty && <span className="text-muted"> · {l.counterparty.name}</span>}</> },
                  { header: 'المبلغ', cell: (l) => <span dir="ltr" className={`whitespace-nowrap font-bold ${l.flow === 'in' ? 'text-primary' : ''}`}>{l.flow === 'in' ? '+' : '-'}{syp(l.amount_minor)}</span> },
                  { header: 'الرصيد بعدها', cell: (l) => <span className="whitespace-nowrap">{syp(l.balance_after_minor)}</span> },
                  { header: 'المرجع', cell: (l) => <Link href={`/entries/${l.reference}`} dir="ltr" className="text-primary">{l.reference}</Link> },
                ]}
              />
              <Pagination page={lines.data.meta.page} lastPage={lines.data.meta.last_page} onChange={setPage} />
            </>
          )}
        </Card>
      </div>
      <ReasonDialog
        open={freeze}
        onClose={() => setFreeze(false)}
        title="تجميد الحساب"
        label="السبب (يراه فريق الامتثال ويُسجَّل)"
        confirmLabel="تجميد"
        danger
        onSubmit={async (reason) => { await api.post(`admin/ledger/accounts/${a.id}/freeze`, { reason }); toast('جُمّد الحساب'); refresh(); }}
      />
    </>
  );
}
