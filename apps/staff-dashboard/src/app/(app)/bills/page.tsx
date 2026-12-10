'use client';

import { useQuery } from '@tanstack/react-query';
import Link from 'next/link';
import { useState } from 'react';

import { dateTime, phone, syp } from '@/kit/format';
import { Card, DataTable, ErrorBox, Loading, Notice, PageHeader, Pagination, StatusBadge, Tabs, useApi } from '@/kit/ui';

type Status = 'processing' | 'paid' | 'refunded';

interface BillRow {
  id: number;
  reference: string;
  biller_name: string;
  account: string;
  amount_minor: number;
  status: Status;
  status_label: string;
  biller_reference: string | null;
  failure_reason: string | null;
  created_at: string;
  user: { id: number; name: string; phone: string };
}

/**
 * Bill payments. "Processing" ones are waiting for the biller's answer:
 * the money is held (never refunded on a guess) and bills:reconcile asks
 * the biller again every five minutes.
 */
export default function BillsPage() {
  const api = useApi();
  const [status, setStatus] = useState<Status>('processing');
  const [page, setPage] = useState(1);
  const list = useQuery({ queryKey: ['bills', status, page], queryFn: () => api.page<BillRow>('admin/bill-payments', { status, page }), refetchInterval: 30_000 });

  return (
    <>
      <PageHeader title="دفعات الفواتير" subtitle="يُحجز المبلغ ثم تُبلَّغ الجهة. إن رفضت يعود المال للعميل فوراً؛ وإن لم تُجب تبقى الدفعة قيد التنفيذ حتى تؤكد." />
      <Tabs value={status} onChange={(s) => { setStatus(s); setPage(1); }} options={[
        { value: 'processing', label: 'قيد التنفيذ' },
        { value: 'paid', label: 'مدفوعة' },
        { value: 'refunded', label: 'أعيد مبلغها' },
      ]} />
      {status === 'processing' && <div className="mb-3"><Notice>دفعة تبقى هنا أكثر من ساعة تعني أن الجهة لا تجيب: تواصل معها قبل أي تصحيح يدوي.</Notice></div>}
      <Card>
        {list.isPending ? <Loading /> : list.isError ? <ErrorBox error={list.error} retry={() => list.refetch()} /> : (
          <>
            <DataTable
              rows={list.data.data}
              rowKey={(b) => b.id}
              empty="لا دفعات هنا."
              columns={[
                { header: 'الجهة', cell: (b) => <><span className="font-semibold">{b.biller_name}</span><p dir="ltr" className="text-end text-xs text-muted">{b.account}</p></> },
                { header: 'العميل', cell: (b) => <Link href={`/customers/${b.user.id}`} className="text-primary">{b.user.name}<span dir="ltr" className="block text-xs text-muted">{phone(b.user.phone)}</span></Link> },
                { header: 'المبلغ', cell: (b) => <span className="whitespace-nowrap font-bold">{syp(b.amount_minor)}</span> },
                { header: 'الحالة', cell: (b) => <><StatusBadge status={b.status === 'refunded' ? 'cancelled' : b.status === 'processing' ? 'pending' : 'paid'} label={b.status_label} />{b.failure_reason && <p className="text-xs text-muted">{b.failure_reason}</p>}</> },
                { header: 'إيصال الجهة', cell: (b) => <span dir="ltr" className="text-xs">{b.biller_reference ?? '—'}</span> },
                { header: 'الوقت', cell: (b) => <span className="whitespace-nowrap">{dateTime(b.created_at)}</span> },
              ]}
            />
            <Pagination page={list.data.meta.page} lastPage={list.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
