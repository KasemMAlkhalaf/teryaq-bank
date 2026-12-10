'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import Link from 'next/link';
import { useParams } from 'next/navigation';
import { useState } from 'react';

import { date, dateTime, phone, syp, walletNumber } from '@/kit/format';
import { Badge, Button, Card, DataTable, ErrorBox, Loading, Notice, PageHeader, ReasonDialog, Select, StatusBadge, useApi, useToast } from '@/kit/ui';
import { useCan } from '@/lib/can';
import { PERMISSIONS as P, ROLE_LABELS } from '@/lib/permissions';
import type { Account, AmlAlert, CardRow, KycItem, StaffUser } from '@/lib/types';

const STAFF_ROLES = ['support', 'compliance', 'finance', 'admin', 'super_admin'];

/** Everything about one person: profile, wallets, identity reviews, alerts, and the actions staff may take. */
export default function CustomerPage() {
  const { id } = useParams<{ id: string }>();
  const api = useApi();
  const can = useCan();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [dialog, setDialog] = useState<null | 'suspend' | 'freeze'>(null);
  const [freezing, setFreezing] = useState<Account | null>(null);
  const [grant, setGrant] = useState('');

  const user = useQuery({ queryKey: ['user', id], queryFn: () => api.get<StaffUser>(`admin/users/${id}`) });
  const accounts = useQuery({
    queryKey: ['user-accounts', id],
    queryFn: () => api.page<Account>('admin/ledger/accounts', { search: user.data!.phone, per_page: 20 }),
    enabled: !!user.data && can(P.ledgerView),
  });
  const kyc = useQuery({ queryKey: ['user-kyc', id], queryFn: () => api.page<KycItem>('admin/kyc', { user_id: id }), enabled: can(P.kycReview) });
  const alerts = useQuery({
    queryKey: ['user-aml', id],
    queryFn: async () => [
      ...(await api.page<AmlAlert>('admin/aml/alerts', { user_id: id, status: 'open' })).data,
      ...(await api.page<AmlAlert>('admin/aml/alerts', { user_id: id, status: 'escalated' })).data,
    ],
    enabled: can(P.amlReview),
  });

  const cards = useQuery({ queryKey: ['user-cards', id], queryFn: () => api.get<CardRow[]>('admin/cards', { user_id: id }) });

  if (user.isPending) return <Loading />;
  if (user.isError) return <ErrorBox error={user.error} retry={() => user.refetch()} />;
  const u = user.data;
  const refresh = () => queryClient.invalidateQueries({ predicate: (q) => String(q.queryKey[1]) === id || q.queryKey[0] === 'users' });
  const mine = (accounts.data?.data ?? []).filter((a) => a.owner?.id === u.id);

  return (
    <>
      <PageHeader
        title={u.name}
        subtitle={<><span dir="ltr">{phone(u.phone)}</span> · {u.kyc.label} · منذ {date(u.created_at)}</>}
        actions={can(P.usersManage) && (u.status === 'active'
          ? <Button variant="danger" onClick={() => setDialog('suspend')}>إيقاف الحساب</Button>
          : <Button onClick={async () => { await api.post(`admin/users/${u.id}/unsuspend`); toast('أُعيد تفعيل الحساب'); refresh(); }}>إعادة التفعيل</Button>)}
      />
      <div className="flex flex-col gap-4">
        {u.status === 'suspended' && <Notice tone="red">الحساب موقوف: {u.suspension_reason}</Notice>}
        {u.security_hold_until && <Notice>الإرسال متوقف حتى {dateTime(u.security_hold_until)} (إعادة تعيين حديثة لكلمة المرور أو الرقم السري).</Notice>}

        <div className="grid gap-4 lg:grid-cols-3">
          <Card title="الملف">
            <dl className="grid grid-cols-2 gap-y-2 text-sm">
              <dt className="text-muted">الحالة</dt><dd><StatusBadge status={u.status} label={u.status === 'active' ? 'فعّال' : 'موقوف'} /></dd>
              <dt className="text-muted">الرقم مؤكَّد</dt><dd>{u.phone_verified ? 'نعم' : 'لا'}</dd>
              <dt className="text-muted">الرقم السري</dt><dd>{u.pin_set ? 'مُنشأ' : 'لم يُنشأ'}</dd>
              <dt className="text-muted">آخر دخول</dt><dd>{dateTime(u.last_login_at)}</dd>
              <dt className="text-muted">الأدوار</dt><dd>{u.roles.map((r) => ROLE_LABELS[r] ?? r).join('، ')}</dd>
            </dl>
            {can(P.usersManage) && (
              <div className="mt-3 flex gap-2 border-t border-line pt-3">
                <Select aria-label="منح دور" value={grant} onChange={(e) => setGrant(e.target.value)}>
                  <option value="">منح دور موظف…</option>
                  {STAFF_ROLES.filter((r) => !u.roles.includes(r)).map((r) => <option key={r} value={r}>{ROLE_LABELS[r]}</option>)}
                </Select>
                <Button size="sm" variant="secondary" disabled={!grant} onClick={async () => {
                  try { await api.post(`admin/users/${u.id}/roles`, { role: grant }); toast('مُنح الدور'); setGrant(''); refresh(); } catch (e) { toast((e as Error).message, 'error'); }
                }}>منح</Button>
              </div>
            )}
          </Card>

          <Card title="المحافظ" className="lg:col-span-2">
            {!can(P.ledgerView) ? <p className="text-muted">لا تملك صلاحية عرض الحسابات.</p> : (
              <DataTable
                rows={mine}
                rowKey={(a) => a.id}
                empty="لا محفظة لهذا المستخدم."
                columns={[
                  { header: 'الحساب', cell: (a) => <Link href={`/accounts/${a.id}`} className="font-semibold text-primary" dir="ltr">{walletNumber(a.number)}</Link> },
                  { header: 'النوع', cell: (a) => a.type_label },
                  { header: 'الرصيد', cell: (a) => <span className="font-bold">{syp(a.balance_minor)}</span> },
                  { header: 'الحالة', cell: (a) => <StatusBadge status={a.status} label={a.status_label} /> },
                  {
                    header: '',
                    cell: (a) => can(P.accountsFreeze) && (a.status === 'active'
                      ? <Button size="sm" variant="danger" onClick={() => { setFreezing(a); setDialog('freeze'); }}>تجميد</Button>
                      : a.status === 'frozen' && <Button size="sm" onClick={async () => { await api.post(`admin/ledger/accounts/${a.id}/unfreeze`); toast('فُكّ التجميد'); refresh(); }}>فكّ التجميد</Button>),
                  },
                ]}
              />
            )}
          </Card>
        </div>

        {(cards.data?.length ?? 0) > 0 && (
          <Card title="البطاقات">
            <DataTable
              rows={cards.data!}
              rowKey={(c) => c.id}
              columns={[
                { header: 'البطاقة', cell: (c) => <span dir="ltr" className="font-semibold">{c.brand} •••• {c.last4}</span> },
                { header: 'الانتهاء', cell: (c) => <span dir="ltr">{c.expiry}</span> },
                { header: 'حد يومي', cell: (c) => syp(c.daily_limit_minor) },
                { header: 'آخر العمليات', cell: (c) => c.transactions.slice(0, 3).map((t) => `${t.merchant_name} ${syp(t.amount_minor)} (${t.status_label})`).join(' · ') || '—' },
                { header: 'الحالة', cell: (c) => <StatusBadge status={c.status} label={c.status_label} /> },
                {
                  header: '',
                  cell: (c) => can(P.accountsFreeze) && c.status !== 'closed' && (
                    <Button size="sm" variant={c.status === 'active' ? 'danger' : 'secondary'} onClick={async () => {
                      await api.post(`admin/cards/${c.id}/status`, { action: c.status === 'active' ? 'freeze' : 'unfreeze' });
                      toast(c.status === 'active' ? 'جُمّدت البطاقة' : 'فُعّلت البطاقة');
                      cards.refetch();
                    }}>{c.status === 'active' ? 'تجميد' : 'تفعيل'}</Button>
                  ),
                },
              ]}
            />
          </Card>
        )}

        {can(P.kycReview) && (
          <Card title="طلبات التوثيق">
            <DataTable
              rows={kyc.data?.data ?? []}
              rowKey={(k) => k.id}
              empty="لم يقدّم وثائق."
              columns={[
                { header: 'الوثيقة', cell: (k) => <Link href={`/kyc/${k.id}`} className="font-semibold text-primary">{k.id_type_label}</Link> },
                { header: 'الحالة', cell: (k) => <StatusBadge status={k.status} label={k.status_label} /> },
                { header: 'التاريخ', cell: (k) => dateTime(k.submitted_at) },
                { header: 'ملاحظة', cell: (k) => k.rejection_reason ?? (k.reviewed_by ? `راجعه ${k.reviewed_by}` : '') },
              ]}
            />
          </Card>
        )}

        {can(P.amlReview) && (
          <Card title="تنبيهات الامتثال المفتوحة">
            <DataTable
              rows={alerts.data ?? []}
              rowKey={(a) => a.id}
              empty="لا تنبيهات مفتوحة."
              columns={[
                { header: 'القاعدة', cell: (a) => a.rule_label },
                { header: 'الخطورة', cell: (a) => <Badge tone={a.severity === 'high' ? 'red' : 'amber'}>{a.severity === 'high' ? 'عالية' : a.severity === 'medium' ? 'متوسطة' : 'منخفضة'}</Badge> },
                { header: 'الحالة', cell: (a) => <StatusBadge status={a.status} label={a.status_label} /> },
                { header: 'التاريخ', cell: (a) => dateTime(a.created_at) },
              ]}
            />
          </Card>
        )}
      </div>

      <ReasonDialog
        open={dialog === 'suspend'}
        onClose={() => setDialog(null)}
        title="إيقاف الحساب"
        label="السبب (يُسجَّل في سجل العمليات)"
        confirmLabel="إيقاف ويخرج من كل الأجهزة"
        danger
        onSubmit={async (reason) => { await api.post(`admin/users/${u.id}/suspend`, { reason }); toast('أُوقف الحساب'); refresh(); }}
      />
      <ReasonDialog
        open={dialog === 'freeze'}
        onClose={() => { setDialog(null); setFreezing(null); }}
        title={`تجميد ${walletNumber(freezing?.number)}`}
        label="السبب (5 أحرف على الأقل)"
        confirmLabel="تجميد"
        danger
        onSubmit={async (reason) => { await api.post(`admin/ledger/accounts/${freezing!.id}/freeze`, { reason }); toast('جُمّد الحساب'); refresh(); }}
      />
    </>
  );
}
