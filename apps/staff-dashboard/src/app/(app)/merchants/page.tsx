'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import Link from 'next/link';
import { useState } from 'react';

import { dateTime, phone, syp } from '@/kit/format';
import { Button, Card, DataTable, Dialog, ErrorBox, Field, Input, Loading, PageHeader, Pagination, ReasonDialog, StatusBadge, Tabs, errorMessage, useApi, useToast } from '@/kit/ui';
import type { Merchant } from '@/lib/types';

type Status = 'pending' | 'active' | 'suspended' | 'rejected';

export default function MerchantsPage() {
  const api = useApi();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [status, setStatus] = useState<Status>('pending');
  const [page, setPage] = useState(1);
  const [approving, setApproving] = useState<Merchant | null>(null);
  const [action, setAction] = useState<{ m: Merchant; kind: 'reject' | 'suspend' } | null>(null);
  const list = useQuery({ queryKey: ['merchants', status, page], queryFn: () => api.page<Merchant>('admin/merchants', { status, page }) });
  const refresh = () => {
    queryClient.invalidateQueries({ queryKey: ['merchants'] });
    queryClient.invalidateQueries({ queryKey: ['overview'] });
  };

  return (
    <>
      <PageHeader title="التجار" subtitle="القبول يفتح للتاجر محفظة ورمز QR للمحل. الموقوف لا يقبل مدفوعات ومفاتيحه لا تعمل." />
      <Tabs value={status} onChange={(s) => { setStatus(s); setPage(1); }} options={[
        { value: 'pending', label: 'طلبات جديدة' },
        { value: 'active', label: 'فعّالون' },
        { value: 'suspended', label: 'موقوفون' },
        { value: 'rejected', label: 'مرفوضون' },
      ]} />
      <Card>
        {list.isPending ? <Loading /> : list.isError ? <ErrorBox error={list.error} retry={() => list.refetch()} /> : (
          <>
            <DataTable
              rows={list.data.data}
              rowKey={(m) => m.id}
              empty="لا تجار هنا."
              columns={[
                { header: 'التاجر', cell: (m) => <><span className="font-semibold">{m.name}</span><p className="text-xs text-muted">{m.category_label} · رمز {m.code}</p></> },
                { header: 'المالك', cell: (m) => <Link href={`/customers/${m.owner.id}`} className="text-primary">{m.owner.name}<span dir="ltr" className="block text-xs text-muted">{phone(m.owner.phone)} · مستوى {m.owner.kyc_level}</span></Link> },
                { header: 'العمولة', cell: (m) => `${m.fee_bp / 100}%` },
                { header: 'الرصيد', cell: (m) => (m.wallet ? syp(m.wallet.balance_minor) : '—') },
                { header: 'الحالة', cell: (m) => <><StatusBadge status={m.status} label={m.status_label} />{m.status_reason && <p className="text-xs text-muted">{m.status_reason}</p>}</> },
                { header: 'منذ', cell: (m) => <span className="whitespace-nowrap">{dateTime(m.created_at)}</span> },
                {
                  header: '',
                  cell: (m) => (
                    <div className="flex gap-1">
                      {m.status === 'pending' && <><Button size="sm" onClick={() => setApproving(m)}>قبول</Button><Button size="sm" variant="danger" onClick={() => setAction({ m, kind: 'reject' })}>رفض</Button></>}
                      {m.status === 'active' && <Button size="sm" variant="danger" onClick={() => setAction({ m, kind: 'suspend' })}>إيقاف</Button>}
                      {m.status === 'suspended' && <Button size="sm" onClick={async () => { await api.post(`admin/merchants/${m.id}/reinstate`, {}); toast('أعيد تفعيل التاجر'); refresh(); }}>إعادة التفعيل</Button>}
                    </div>
                  ),
                },
              ]}
            />
            <Pagination page={list.data.meta.page} lastPage={list.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
      {approving && <ApproveDialog merchant={approving} onClose={() => setApproving(null)} onDone={() => { toast('قُبل التاجر وفُتحت محفظته'); refresh(); }} />}
      <ReasonDialog
        open={!!action}
        onClose={() => setAction(null)}
        title={action?.kind === 'reject' ? `رفض ${action.m.name}` : `إيقاف ${action?.m.name ?? ''}`}
        confirmLabel={action?.kind === 'reject' ? 'رفض' : 'إيقاف'}
        danger
        onSubmit={async (reason) => { await api.post(`admin/merchants/${action!.m.id}/${action!.kind}`, { reason }); toast('تم'); refresh(); }}
      />
    </>
  );
}

function ApproveDialog({ merchant, onClose, onDone }: { merchant: Merchant; onClose: () => void; onDone: () => void }) {
  const api = useApi();
  const [percent, setPercent] = useState(String(merchant.fee_bp / 100));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string>();
  return (
    <Dialog open onClose={onClose} title={`قبول ${merchant.name}`}>
      <form className="flex flex-col gap-3" onSubmit={async (e) => {
        e.preventDefault();
        const bp = Math.round(Number(percent) * 100);
        if (!Number.isFinite(bp) || bp < 0 || bp > 1000) return setError('العمولة بين 0% و10%.');
        setBusy(true);
        try { await api.post(`admin/merchants/${merchant.id}/approve`, { fee_bp: bp }); onDone(); onClose(); } catch (err) { setError(errorMessage(err)); } finally { setBusy(false); }
      }}>
        <Field label="عمولة التاجر %" hint="تُخصم من كل دفعة يستلمها التاجر؛ الزبون لا يدفع رسوماً." error={error}>
          {(id) => <Input id={id} dir="ltr" inputMode="decimal" value={percent} onChange={(e) => setPercent(e.target.value)} />}
        </Field>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>رجوع</Button>
          <Button type="submit" loading={busy}>قبول وفتح المحفظة</Button>
        </div>
      </form>
    </Dialog>
  );
}
