'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import Link from 'next/link';
import { useState } from 'react';

import { phone, syp, walletNumber } from '@/kit/format';
import { Button, ButtonLink, Card, DataTable, Dialog, ErrorBox, Field, Input, Loading, Notice, PageHeader, StatusBadge, errorMessage, useApi, useToast } from '@/kit/ui';
import { useCan } from '@/lib/can';
import { PERMISSIONS as P } from '@/lib/permissions';
import type { Account, StaffUser } from '@/lib/types';

/** The agent network: shops that turn cash into wallet money and back. */
export default function AgentsPage() {
  const api = useApi();
  const can = useCan();
  const [adding, setAdding] = useState(false);
  const agents = useQuery({ queryKey: ['agents'], queryFn: () => api.page<Account>('admin/agents') });

  return (
    <>
      <PageHeader
        title="الوكلاء"
        subtitle="رصيد الوكيل مال إلكتروني يبيعه للعملاء مقابل النقد. يُموَّل بإيداع نقدي في البنك بموافقة شخصين."
        actions={<>
          {can(P.ledgerAdjust) && <ButtonLink href="/requests?new=agent_float" variant="secondary">تمويل رصيد وكيل</ButtonLink>}
          <Button onClick={() => setAdding(true)}>تسجيل وكيل</Button>
        </>}
      />
      <Card>
        {agents.isPending ? <Loading /> : agents.isError ? <ErrorBox error={agents.error} /> : (
          <DataTable
            rows={agents.data.data}
            rowKey={(a) => a.id}
            empty="لا وكلاء بعد."
            columns={[
              { header: 'المحل', cell: (a) => <Link href={`/accounts/${a.id}`} className="font-semibold text-primary">{a.name}</Link> },
              { header: 'رقم الرصيد', cell: (a) => <span dir="ltr">{walletNumber(a.number)}</span> },
              { header: 'صاحبه', cell: (a) => a.owner && <Link href={`/customers/${a.owner.id}`} className="text-primary">{a.owner.name}<span dir="ltr" className="block text-xs text-muted">{phone(a.owner.phone)}</span></Link> },
              { header: 'الرصيد', cell: (a) => <span className="font-bold">{syp(a.balance_minor)}</span> },
              { header: 'الحالة', cell: (a) => <StatusBadge status={a.status} label={a.status_label} /> },
            ]}
          />
        )}
      </Card>
      {adding && <AddAgent onClose={() => setAdding(false)} />}
    </>
  );
}

function AddAgent({ onClose }: { onClose: () => void }) {
  const api = useApi();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [search, setSearch] = useState('');
  const [user, setUser] = useState<StaffUser | null>(null);
  const [business, setBusiness] = useState('');
  const [error, setError] = useState<string>();
  const [busy, setBusy] = useState(false);

  async function find() {
    setError(undefined);
    const found = await api.page<StaffUser>('admin/users', { search, per_page: 1 });
    if (!found.data.length) return setError('لا مستخدم بهذا الرقم.');
    setUser(found.data[0]);
  }

  return (
    <Dialog open onClose={onClose} title="تسجيل وكيل جديد">
      <div className="flex flex-col gap-3">
        {error && <Notice tone="red">{error}</Notice>}
        <div className="flex items-end gap-2">
          <div className="flex-1"><Field label="موبايل صاحب المحل">{(id) => <Input id={id} dir="ltr" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="09XX XXX XXX" />}</Field></div>
          <Button variant="secondary" onClick={find}>بحث</Button>
        </div>
        {user && (
          <>
            <Notice tone="green">{user.name} · {user.kyc.label} · {user.phone_verified ? 'الرقم مؤكَّد' : 'الرقم غير مؤكَّد'}</Notice>
            <Field label="اسم المحل (يظهر للعملاء عند الإيداع)">{(id) => <Input id={id} value={business} onChange={(e) => setBusiness(e.target.value)} />}</Field>
            <div className="flex justify-end gap-2">
              <Button variant="secondary" onClick={onClose}>رجوع</Button>
              <Button loading={busy} disabled={business.trim().length < 3} onClick={async () => {
                setBusy(true);
                try {
                  await api.post('admin/agents', { user_id: user.id, business_name: business.trim() });
                  toast('سُجّل الوكيل؛ يحتاج تمويل رصيده قبل أن يبدأ');
                  queryClient.invalidateQueries({ queryKey: ['agents'] });
                  onClose();
                } catch (e) { setError(errorMessage(e)); } finally { setBusy(false); }
              }}>تسجيل</Button>
            </div>
          </>
        )}
      </div>
    </Dialog>
  );
}
