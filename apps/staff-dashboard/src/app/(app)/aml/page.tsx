'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import Link from 'next/link';
import { useState } from 'react';

import { dateTime, phone, syp } from '@/kit/format';
import { Badge, Button, Card, DataTable, Dialog, ErrorBox, Field, Loading, Notice, PageHeader, Pagination, Select, StatusBadge, Tabs, Textarea, errorMessage, useApi, useToast } from '@/kit/ui';
import type { AmlAlert } from '@/lib/types';

type Status = 'open' | 'escalated' | 'cleared';

const SEVERITY: Record<AmlAlert['severity'], [string, 'red' | 'amber' | 'gray']> = { high: ['عالية', 'red'], medium: ['متوسطة', 'amber'], low: ['منخفضة', 'gray'] };

/** What a rule saw, in words (details come from the API as raw numbers). */
function describe(a: AmlAlert): string {
  const d = a.details as Record<string, number | string>;
  switch (a.rule) {
    case 'large_transaction': return `${d.direction === 'in' ? 'استلم' : 'أرسل'} ${syp(Number(d.amount_minor))} دفعة واحدة`;
    case 'structuring': return `${d.count_24h} عمليات خلال 24 ساعة قرب حد الإبلاغ، مجموعها ${syp(Number(d.total_minor))}`;
    case 'velocity': return `${d.count_1h} عملية خروج خلال ساعة، مجموعها ${syp(Number(d.total_minor))}`;
    case 'new_account': return `حساب جديد ${d.direction === 'in' ? 'استلم' : 'أرسل'} ${syp(Number(d.amount_minor))}`;
    default: return '';
  }
}

export default function AmlPage() {
  const api = useApi();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [status, setStatus] = useState<Status>('open');
  const [page, setPage] = useState(1);
  const [resolving, setResolving] = useState<AmlAlert | null>(null);
  const list = useQuery({ queryKey: ['aml', status, page], queryFn: () => api.page<AmlAlert>('admin/aml/alerts', { status, page }) });

  return (
    <>
      <PageHeader title="تنبيهات غسل الأموال" subtitle="القواعد تنبّه ولا توقف الدفع. راجع كل تنبيه: لا شبهة، أو أحِله للتحقيق (وجمّد الحساب من ملف العميل إن لزم)." />
      <Tabs value={status} onChange={(s) => { setStatus(s); setPage(1); }} options={[
        { value: 'open', label: 'مفتوحة' },
        { value: 'escalated', label: 'مُحالة للتحقيق' },
        { value: 'cleared', label: 'لا شبهة' },
      ]} />
      <Card>
        {list.isPending ? <Loading /> : list.isError ? <ErrorBox error={list.error} retry={() => list.refetch()} /> : (
          <>
            <DataTable
              rows={list.data.data}
              rowKey={(a) => a.id}
              empty="لا تنبيهات هنا."
              columns={[
                { header: 'الخطورة', cell: (a) => <Badge tone={SEVERITY[a.severity][1]}>{SEVERITY[a.severity][0]}</Badge> },
                { header: 'القاعدة', cell: (a) => <><span className="font-semibold">{a.rule_label}</span><p className="text-xs text-muted">{describe(a)}</p></> },
                { header: 'العميل', cell: (a) => <Link href={`/customers/${a.user.id}`} className="text-primary">{a.user.name}<span dir="ltr" className="block text-xs text-muted">{phone(a.user.phone)}</span></Link> },
                { header: 'العملية', cell: (a) => a.details.reference ? <Link href={`/entries/${a.details.reference}`} dir="ltr" className="text-primary">{String(a.details.reference)}</Link> : '—' },
                { header: 'التاريخ', cell: (a) => <span className="whitespace-nowrap">{dateTime(a.created_at)}</span> },
                { header: '', cell: (a) => a.status === 'open' ? <Button size="sm" onClick={() => setResolving(a)}>مراجعة</Button> : <><StatusBadge status={a.status} label={a.status_label} /><p className="text-xs text-muted">{a.reviewed_by}: {a.review_note}</p></> },
              ]}
            />
            <Pagination page={list.data.meta.page} lastPage={list.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
      {resolving && (
        <ResolveDialog
          alert={resolving}
          onClose={() => setResolving(null)}
          onSubmit={async (resolution, note) => {
            await api.post(`admin/aml/alerts/${resolving.id}/resolve`, { resolution, note });
            toast(resolution === 'escalated' ? 'أُحيل للتحقيق' : 'أُغلق: لا شبهة');
            queryClient.invalidateQueries({ queryKey: ['aml'] });
            queryClient.invalidateQueries({ queryKey: ['overview'] });
          }}
        />
      )}
    </>
  );
}

function ResolveDialog({ alert, onClose, onSubmit }: { alert: AmlAlert; onClose: () => void; onSubmit: (r: 'cleared' | 'escalated', note: string) => Promise<void> }) {
  const [resolution, setResolution] = useState<'cleared' | 'escalated'>('cleared');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string>();
  return (
    <Dialog open onClose={onClose} title={`مراجعة: ${alert.rule_label}`}>
      <form className="flex flex-col gap-3" onSubmit={async (e) => {
        e.preventDefault();
        setBusy(true);
        try { await onSubmit(resolution, note); onClose(); } catch (err) { setError(errorMessage(err)); } finally { setBusy(false); }
      }}>
        <Notice>{describe(alert)}</Notice>
        <Field label="القرار">{(id) => (
          <Select id={id} value={resolution} onChange={(e) => setResolution(e.target.value as 'cleared' | 'escalated')}>
            <option value="cleared">لا شبهة (أغلق التنبيه)</option>
            <option value="escalated">أحِل للتحقيق</option>
          </Select>
        )}</Field>
        <Field label="الملاحظة (مطلوبة، تُسجَّل)" error={error}>{(id) => <Textarea id={id} value={note} onChange={(e) => setNote(e.target.value)} required minLength={5} />}</Field>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>رجوع</Button>
          <Button type="submit" variant={resolution === 'escalated' ? 'danger' : 'primary'} loading={busy}>حفظ القرار</Button>
        </div>
      </form>
    </Dialog>
  );
}
