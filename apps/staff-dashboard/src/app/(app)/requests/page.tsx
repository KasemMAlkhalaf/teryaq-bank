'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { Suspense, useEffect, useState } from 'react';

import { dateTime, poundsToMinor, syp } from '@/kit/format';
import { useSession } from '@/kit/shell';
import { Button, Card, DataTable, Dialog, ErrorBox, Field, Input, Loading, Notice, PageHeader, Pagination, ReasonDialog, Select, StatusBadge, Tabs, Textarea, errorMessage, fieldError, useApi, useToast } from '@/kit/ui';
import { useCan } from '@/lib/can';
import { PERMISSIONS as P } from '@/lib/permissions';
import type { LedgerRequest } from '@/lib/types';

type Status = 'pending' | 'approved' | 'rejected' | 'failed';
type Kind = LedgerRequest['type'];

/**
 * The two-person rule (ADR-7): every posting staff make by hand — funding an
 * agent, a correction, a reversal — is asked by one person and approved by
 * another. The API refuses self-approval; this page doesn't even offer it.
 */
export default function RequestsPage() {
  return <Suspense fallback={<Loading />}><Requests /></Suspense>;
}

function Requests() {
  const api = useApi();
  const can = useCan();
  const me = useSession().data;
  const toast = useToast();
  const params = useSearchParams();
  const queryClient = useQueryClient();
  const [status, setStatus] = useState<Status>('pending');
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState<{ type: Kind; reference?: string } | null>(null);
  const [rejecting, setRejecting] = useState<LedgerRequest | null>(null);
  const list = useQuery({ queryKey: ['requests', status, page], queryFn: () => api.page<LedgerRequest>('admin/ledger/requests', { status, page }) });

  // Deep links from other pages: ?reverse=TB… (an entry) or ?new=agent_float.
  useEffect(() => {
    const reverse = params.get('reverse');
    const kind = params.get('new') as Kind | null;
    if (reverse) setCreating({ type: 'reversal', reference: reverse });
    else if (kind) setCreating({ type: kind });
  }, [params]);

  const refresh = () => {
    queryClient.invalidateQueries({ queryKey: ['requests'] });
    queryClient.invalidateQueries({ queryKey: ['overview'] });
  };

  async function approve(r: LedgerRequest) {
    try {
      const done = await api.post<LedgerRequest>(`admin/ledger/requests/${r.id}/approve`, {});
      toast(`اعتُمد ونُفّذ: ${done.entry}`);
    } catch (e) {
      toast(errorMessage(e), 'error');
    }
    refresh();
  }

  return (
    <>
      <PageHeader
        title="طلبات الاعتماد"
        subtitle="أي قيد يدوي يطلبه موظف ويعتمده موظف آخر. لا يتحرك المال قبل الاعتماد."
        actions={can(P.ledgerAdjust) && (
          <Select aria-label="طلب جديد" value="" onChange={(e) => e.target.value && setCreating({ type: e.target.value as Kind })} className="w-48">
            <option value="">+ طلب جديد…</option>
            <option value="agent_float">تمويل رصيد وكيل</option>
            <option value="adjustment">قيد تصحيح</option>
            <option value="reversal">عكس عملية</option>
          </Select>
        )}
      />
      <Tabs value={status} onChange={(s) => { setStatus(s); setPage(1); }} options={[
        { value: 'pending', label: 'بانتظار الاعتماد' },
        { value: 'approved', label: 'منفّذة' },
        { value: 'rejected', label: 'مرفوضة' },
        { value: 'failed', label: 'تعذّر تنفيذها' },
      ]} />
      <Card>
        {list.isPending ? <Loading /> : list.isError ? <ErrorBox error={list.error} retry={() => list.refetch()} /> : (
          <>
            <DataTable
              rows={list.data.data}
              rowKey={(r) => r.id}
              empty="لا طلبات هنا."
              columns={[
                { header: 'النوع', cell: (r) => <><span className="font-semibold">{r.type_label}</span><p className="text-xs text-muted" dir="ltr">{Object.values(r.payload).join(' · ')}</p></> },
                { header: 'المبلغ', cell: (r) => <span className="whitespace-nowrap font-bold">{syp(r.amount_minor)}</span> },
                { header: 'السبب', cell: (r) => r.reason },
                { header: 'طلبه', cell: (r) => <>{r.requested_by.name}<p className="text-xs text-muted">{dateTime(r.created_at)}</p></> },
                {
                  header: '',
                  cell: (r) => r.status === 'pending' ? (
                    r.requested_by.id === me?.id
                      ? <span className="text-xs text-muted">ينتظر موظفاً آخر</span>
                      : can(P.ledgerApprove) && <div className="flex gap-1"><Button size="sm" onClick={() => approve(r)}>اعتماد وتنفيذ</Button><Button size="sm" variant="danger" onClick={() => setRejecting(r)}>رفض</Button></div>
                  ) : (
                    <><StatusBadge status={r.status} label={r.status_label} />
                      <p className="text-xs text-muted">{r.reviewed_by?.name}{r.review_note ? `: ${r.review_note}` : ''}</p>
                      {r.entry && <Link href={`/entries/${r.entry}`} dir="ltr" className="text-xs text-primary">{r.entry}</Link>}</>
                  ),
                },
              ]}
            />
            <Pagination page={list.data.meta.page} lastPage={list.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
      {creating && <CreateRequest initial={creating} onClose={() => setCreating(null)} onDone={() => { toast('أُرسل الطلب؛ يحتاج اعتماد موظف آخر'); setStatus('pending'); refresh(); }} />}
      <ReasonDialog
        open={!!rejecting}
        onClose={() => setRejecting(null)}
        title="رفض الطلب"
        label="الملاحظة"
        confirmLabel="رفض"
        danger
        onSubmit={async (note) => { await api.post(`admin/ledger/requests/${rejecting!.id}/reject`, { note }); toast('رُفض الطلب'); refresh(); }}
      />
    </>
  );
}

function CreateRequest({ initial, onClose, onDone }: { initial: { type: Kind; reference?: string }; onClose: () => void; onDone: () => void }) {
  const api = useApi();
  const [type, setType] = useState<Kind>(initial.type);
  const [account, setAccount] = useState('');
  const [debit, setDebit] = useState('');
  const [credit, setCredit] = useState('');
  const [amount, setAmount] = useState('');
  const [receipt, setReceipt] = useState('');
  const [reference, setReference] = useState(initial.reference ?? '');
  const [reason, setReason] = useState('');
  const [error, setError] = useState<unknown>();
  const [busy, setBusy] = useState(false);
  const minor = poundsToMinor(amount);

  const payload =
    type === 'agent_float' ? { account: account.replace(/\s/g, ''), amount_minor: minor, bank_receipt: receipt }
    : type === 'adjustment' ? { debit_account: debit.replace(/\s/g, ''), credit_account: credit.replace(/\s/g, ''), amount_minor: minor }
    : { reference: reference.trim().toUpperCase() };

  return (
    <Dialog open onClose={onClose} title="طلب جديد على الدفتر">
      <form className="flex flex-col gap-3" onSubmit={async (e) => {
        e.preventDefault();
        setBusy(true);
        setError(undefined);
        try { await api.post('admin/ledger/requests', { type, payload, reason }); onDone(); onClose(); } catch (err) { setError(err); } finally { setBusy(false); }
      }}>
        {error ? <Notice tone="red">{errorMessage(error)}</Notice> : null}
        <Field label="النوع">{(id) => (
          <Select id={id} value={type} onChange={(e) => setType(e.target.value as Kind)}>
            <option value="agent_float">تمويل رصيد وكيل (أحضر نقداً إلى البنك)</option>
            <option value="adjustment">قيد تصحيح بين حسابين</option>
            <option value="reversal">عكس عملية سابقة</option>
          </Select>
        )}</Field>
        {type === 'agent_float' && <>
          <Field label="رقم رصيد الوكيل" error={fieldError(error, 'account')}>{(id) => <Input id={id} dir="ltr" value={account} onChange={(e) => setAccount(e.target.value)} />}</Field>
          <Field label="رقم إيصال الإيداع النقدي" error={fieldError(error, 'bank_receipt')}>{(id) => <Input id={id} dir="ltr" value={receipt} onChange={(e) => setReceipt(e.target.value)} />}</Field>
        </>}
        {type === 'adjustment' && <>
          <Field label="الحساب المدين (يُخصم منه إن كان محفظة)" error={fieldError(error, 'debit_account')}>{(id) => <Input id={id} dir="ltr" value={debit} onChange={(e) => setDebit(e.target.value)} placeholder="SYS-SUSPENSE أو رقم محفظة" />}</Field>
          <Field label="الحساب الدائن (يُضاف إليه إن كان محفظة)" error={fieldError(error, 'credit_account')}>{(id) => <Input id={id} dir="ltr" value={credit} onChange={(e) => setCredit(e.target.value)} />}</Field>
        </>}
        {type === 'reversal'
          ? <Field label="مرجع العملية" error={fieldError(error, 'reference')}>{(id) => <Input id={id} dir="ltr" value={reference} onChange={(e) => setReference(e.target.value)} placeholder="TB…" />}</Field>
          : <Field label="المبلغ (ل.س)" error={fieldError(error, 'amount_minor')} hint={minor ? syp(minor) : undefined}>{(id) => <Input id={id} dir="ltr" inputMode="numeric" value={amount} onChange={(e) => setAmount(e.target.value)} />}</Field>}
        <Field label="السبب (يراه المعتمِد ويُسجَّل)" error={fieldError(error, 'reason')}>{(id) => <Textarea id={id} value={reason} onChange={(e) => setReason(e.target.value)} required minLength={5} />}</Field>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>رجوع</Button>
          <Button type="submit" loading={busy}>إرسال للاعتماد</Button>
        </div>
      </form>
    </Dialog>
  );
}
