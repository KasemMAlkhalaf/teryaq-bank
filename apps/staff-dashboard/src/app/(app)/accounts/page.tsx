'use client';

import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'next/navigation';
import { useState } from 'react';

import { syp, walletNumber } from '@/kit/format';
import { Button, Card, DataTable, ErrorBox, Input, Loading, PageHeader, Pagination, Tabs, StatusBadge, useApi } from '@/kit/ui';
import type { Account } from '@/lib/types';

type TypeFilter = '' | 'customer_wallet' | 'merchant_wallet' | 'agent_wallet' | 'system';

export default function AccountsPage() {
  const api = useApi();
  const router = useRouter();
  const [type, setType] = useState<TypeFilter>('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [reference, setReference] = useState('');
  const accounts = useQuery({
    queryKey: ['accounts', type, search, page],
    queryFn: () => api.page<Account>('admin/ledger/accounts', { type, search, page }),
  });

  return (
    <>
      <PageHeader
        title="الحسابات والقيود"
        subtitle="كل حساب على الدفتر: محافظ العملاء والتجار والوكلاء، وحسابات البنك الداخلية."
        actions={
          <form className="flex gap-2" onSubmit={(e) => { e.preventDefault(); if (reference.trim()) router.push(`/entries/${reference.trim().toUpperCase()}`); }}>
            <Input aria-label="مرجع عملية" dir="ltr" placeholder="TB…" value={reference} onChange={(e) => setReference(e.target.value)} className="w-44" />
            <Button type="submit" variant="secondary">فتح القيد</Button>
          </form>
        }
      />
      <Tabs
        value={type}
        onChange={(v) => { setType(v); setPage(1); }}
        options={[
          { value: '', label: 'الكل' },
          { value: 'customer_wallet', label: 'محافظ العملاء' },
          { value: 'merchant_wallet', label: 'التجار' },
          { value: 'agent_wallet', label: 'الوكلاء' },
          { value: 'system', label: 'حسابات البنك' },
        ]}
      />
      <Card>
        <Input type="search" aria-label="بحث" placeholder="رقم الحساب، الموبايل أو الاسم" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} className="mb-3 max-w-xs" />
        {accounts.isPending ? <Loading /> : accounts.isError ? <ErrorBox error={accounts.error} retry={() => accounts.refetch()} /> : (
          <>
            <DataTable
              rows={accounts.data.data}
              rowKey={(a) => a.id}
              onRowClick={(a) => router.push(`/accounts/${a.id}`)}
              columns={[
                { header: 'رقم الحساب', cell: (a) => <span dir="ltr" className="whitespace-nowrap font-semibold">{walletNumber(a.number)}</span> },
                { header: 'الاسم', cell: (a) => a.name ?? '—' },
                { header: 'النوع', cell: (a) => a.type_label },
                { header: 'الرصيد', cell: (a) => <span className="whitespace-nowrap font-bold">{syp(a.balance_minor)}</span> },
                { header: 'الحالة', cell: (a) => <StatusBadge status={a.status} label={a.status_label} /> },
              ]}
            />
            <Pagination page={accounts.data.meta.page} lastPage={accounts.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
