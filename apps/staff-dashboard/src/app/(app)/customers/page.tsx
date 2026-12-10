'use client';

import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'next/navigation';
import { useState } from 'react';

import { dateTime, phone } from '@/kit/format';
import { Badge, Card, DataTable, ErrorBox, Input, Loading, PageHeader, Pagination, Select, StatusBadge, useApi } from '@/kit/ui';
import { ROLE_LABELS } from '@/lib/permissions';
import type { StaffUser } from '@/lib/types';

export default function CustomersPage() {
  const api = useApi();
  const router = useRouter();
  const [search, setSearch] = useState('');
  const [role, setRole] = useState('');
  const [page, setPage] = useState(1);
  const users = useQuery({
    queryKey: ['users', search, role, page],
    queryFn: () => api.page<StaffUser>('admin/users', { search, role, page }),
  });

  return (
    <>
      <PageHeader title="العملاء والمستخدمون" subtitle="ابحث برقم الموبايل بأي صيغة، أو بالاسم." />
      <Card>
        <div className="mb-3 flex flex-wrap gap-2">
          <Input type="search" aria-label="بحث" placeholder="0933 123 456 أو الاسم" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} className="max-w-xs" />
          <Select aria-label="الدور" value={role} onChange={(e) => { setRole(e.target.value); setPage(1); }} className="max-w-[12rem]">
            <option value="">كل الأدوار</option>
            {Object.entries(ROLE_LABELS).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </Select>
        </div>
        {users.isPending ? <Loading /> : users.isError ? <ErrorBox error={users.error} retry={() => users.refetch()} /> : (
          <>
            <DataTable
              rows={users.data.data}
              rowKey={(u) => u.id}
              onRowClick={(u) => router.push(`/customers/${u.id}`)}
              empty="لا نتائج."
              columns={[
                { header: 'الاسم', cell: (u) => <span className="font-semibold">{u.name}</span> },
                { header: 'الموبايل', cell: (u) => <span dir="ltr" className="whitespace-nowrap">{phone(u.phone)}</span> },
                { header: 'التوثيق', cell: (u) => <Badge tone={u.kyc.level >= 2 ? 'green' : u.kyc.level === 1 ? 'amber' : 'gray'}>{u.kyc.label}</Badge> },
                { header: 'الأدوار', cell: (u) => u.roles.map((r) => ROLE_LABELS[r] ?? r).join('، ') },
                { header: 'الحالة', cell: (u) => <StatusBadge status={u.status} label={u.status === 'active' ? 'فعّال' : 'موقوف'} /> },
                { header: 'آخر دخول', cell: (u) => <span className="whitespace-nowrap text-muted">{dateTime(u.last_login_at)}</span> },
              ]}
            />
            <Pagination page={users.data.meta.page} lastPage={users.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
