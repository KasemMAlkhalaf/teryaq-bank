'use client';

import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { dateTime } from '@/kit/format';
import { Card, DataTable, ErrorBox, Input, Loading, PageHeader, Pagination, useApi } from '@/kit/ui';
import type { AuditLog } from '@/lib/types';

const ACTIONS: Record<string, string> = {
  'auth.login': 'دخول',
  'auth.phone_verified': 'تأكيد رقم',
  'auth.password_reset': 'استعادة كلمة المرور',
  'auth.password_changed': 'تغيير كلمة المرور',
  'auth.pin_set': 'إنشاء رقم سري',
  'auth.pin_changed': 'تغيير رقم سري',
  'auth.pin_reset': 'إعادة تعيين رقم سري',
  'auth.pin_locked': 'قفل الرقم السري',
  'account.opened': 'فتح حساب',
  'account.viewed': 'اطلاع على حساب عميل',
  'account.frozen': 'تجميد حساب',
  'account.unfrozen': 'فك تجميد',
  'kyc.submitted': 'تقديم وثائق',
  'kyc.submission_viewed': 'اطلاع على طلب توثيق',
  'kyc.document_viewed': 'اطلاع على وثيقة هوية',
  'kyc.approved': 'قبول توثيق',
  'kyc.rejected': 'رفض توثيق',
  'aml.alert_cleared': 'تنبيه: لا شبهة',
  'aml.alert_escalated': 'تنبيه: إحالة للتحقيق',
  'ledger.request_created': 'طلب على الدفتر',
  'ledger.request_approved': 'اعتماد طلب',
  'ledger.request_rejected': 'رفض طلب',
  'ledger.request_failed': 'تعذّر تنفيذ طلب',
  'ledger.entry_reversed': 'عكس عملية',
  'agent.registered': 'تسجيل وكيل',
  'merchant.applied': 'طلب تاجر',
  'merchant.approved': 'قبول تاجر',
  'merchant.reject': 'رفض تاجر',
  'merchant.suspend': 'إيقاف تاجر',
  'merchant.reinstate': 'إعادة تفعيل تاجر',
  'merchant.key_created': 'مفتاح ربط جديد',
  'merchant.key_revoked': 'إلغاء مفتاح ربط',
  'merchant.payout': 'تحويل رصيد تاجر',
  'card.issued': 'إصدار بطاقة',
  'card.freeze': 'تجميد بطاقة',
  'card.unfreeze': 'تفعيل بطاقة',
  'card.close': 'إلغاء بطاقة',
  'user.suspended': 'إيقاف مستخدم',
  'user.unsuspended': 'إعادة تفعيل مستخدم',
  'user.role_granted': 'منح دور',
  'user.role_revoked': 'سحب دور',
};

/** Who did what, when, from where. Append-only (the database refuses edits). */
export default function AuditPage() {
  const api = useApi();
  const [action, setAction] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);
  const logs = useQuery({ queryKey: ['audit', action, from, to, page], queryFn: () => api.page<AuditLog>('admin/audit-logs', { action, from, to, page, per_page: 50 }) });

  return (
    <>
      <PageHeader title="سجل العمليات" subtitle="لا يمكن تعديله ولا حذفه، حتى من داخل قاعدة البيانات." />
      <Card>
        <div className="mb-3 flex flex-wrap gap-2">
          <Input list="audit-actions" aria-label="العملية" placeholder="العملية (مثال: kyc.)" dir="ltr" value={action} onChange={(e) => { setAction(e.target.value); setPage(1); }} className="max-w-xs" />
          <datalist id="audit-actions">{Object.entries(ACTIONS).map(([v, l]) => <option key={v} value={v}>{l}</option>)}</datalist>
          <Input type="date" aria-label="من" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1); }} className="max-w-[11rem]" />
          <Input type="date" aria-label="إلى" value={to} onChange={(e) => { setTo(e.target.value); setPage(1); }} className="max-w-[11rem]" />
        </div>
        {logs.isPending ? <Loading /> : logs.isError ? <ErrorBox error={logs.error} retry={() => logs.refetch()} /> : (
          <>
            <DataTable
              rows={logs.data.data}
              rowKey={(l) => l.id}
              columns={[
                { header: 'الوقت', cell: (l) => <span className="whitespace-nowrap">{dateTime(l.created_at)}</span> },
                { header: 'العملية', cell: (l) => <>{ACTIONS[l.action] ?? l.action}<p dir="ltr" className="text-end text-xs text-muted">{l.action}</p></> },
                { header: 'من', cell: (l) => l.actor?.name ?? 'النظام' },
                { header: 'على', cell: (l) => (l.subject_type ? <span dir="ltr">{l.subject_type} #{l.subject_id}</span> : '—') },
                { header: 'تفاصيل', cell: (l) => <code dir="ltr" className="block max-w-xs truncate text-xs text-muted">{l.properties && Object.keys(l.properties).length ? JSON.stringify(l.properties) : ''}</code> },
                { header: 'العنوان', cell: (l) => <span dir="ltr" className="text-xs text-muted">{l.ip_address ?? ''}</span> },
              ]}
            />
            <Pagination page={logs.data.meta.page} lastPage={logs.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
