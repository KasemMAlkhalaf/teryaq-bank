'use client';

import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'next/navigation';
import { useState } from 'react';

import { date, dateTime, phone } from '@/kit/format';
import { Card, DataTable, ErrorBox, Loading, PageHeader, Pagination, StatusBadge, Tabs, useApi } from '@/kit/ui';
import type { KycItem } from '@/lib/types';

type Status = 'pending' | 'approved' | 'rejected';

/** The identity review queue, oldest first. */
export default function KycQueuePage() {
  const api = useApi();
  const router = useRouter();
  const [status, setStatus] = useState<Status>('pending');
  const [page, setPage] = useState(1);
  const list = useQuery({ queryKey: ['kyc', status, page], queryFn: () => api.page<KycItem>('admin/kyc', { status, page }) });

  return (
    <>
      <PageHeader title="توثيق الهوية" subtitle="راجع الوثيقة والصورة الشخصية ثم اقبل أو ارفض. القبول يرفع العميل للمستوى 2." />
      <Tabs value={status} onChange={(s) => { setStatus(s); setPage(1); }} options={[
        { value: 'pending', label: 'بانتظار المراجعة' },
        { value: 'approved', label: 'مقبولة' },
        { value: 'rejected', label: 'مرفوضة' },
      ]} />
      <Card>
        {list.isPending ? <Loading /> : list.isError ? <ErrorBox error={list.error} retry={() => list.refetch()} /> : (
          <>
            <DataTable
              rows={list.data.data}
              rowKey={(k) => k.id}
              onRowClick={(k) => router.push(`/kyc/${k.id}`)}
              empty={status === 'pending' ? 'لا طلبات تنتظر. عمل رائع.' : 'لا شيء هنا.'}
              columns={[
                { header: 'العميل', cell: (k) => <><span className="font-semibold">{k.user.name}</span><p dir="ltr" className="text-end text-xs text-muted">{phone(k.user.phone)}</p></> },
                { header: 'الوثيقة', cell: (k) => <>{k.id_type_label}<p dir="ltr" className="text-end text-xs text-muted">{k.id_number}</p></> },
                { header: 'الاسم في الوثيقة', cell: (k) => k.full_name },
                { header: 'الميلاد', cell: (k) => date(k.birth_date) },
                { header: 'قُدّم', cell: (k) => <span className="whitespace-nowrap">{dateTime(k.submitted_at)}</span> },
                { header: 'الحالة', cell: (k) => <StatusBadge status={k.status} label={k.status_label} /> },
              ]}
            />
            <Pagination page={list.data.meta.page} lastPage={list.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
