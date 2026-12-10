'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import { useEffect, useState } from 'react';

import { date, dateTime, phone } from '@/kit/format';
import { Button, Card, ErrorBox, Loading, Notice, PageHeader, ReasonDialog, StatusBadge, errorMessage, useApi, useToast } from '@/kit/ui';
import type { KycItem } from '@/lib/types';

/** Front, back, then the selfie: the order a reviewer compares them in. */
const ORDER = ['front', 'back', 'selfie'];

/**
 * One identity review. The documents are private: they are fetched through
 * the session and shown from memory (never a public link), and every view
 * is recorded in the audit log by the API.
 */
export default function KycReviewPage() {
  const { id } = useParams<{ id: string }>();
  const api = useApi();
  const toast = useToast();
  const router = useRouter();
  const queryClient = useQueryClient();
  const [rejecting, setRejecting] = useState(false);
  const [busy, setBusy] = useState(false);
  const item = useQuery({ queryKey: ['kyc-item', id], queryFn: () => api.get<KycItem>(`admin/kyc/${id}`), staleTime: Infinity });

  if (item.isPending) return <Loading />;
  if (item.isError) return <ErrorBox error={item.error} />;
  const k = item.data;
  const done = () => {
    queryClient.invalidateQueries({ queryKey: ['kyc'] });
    queryClient.invalidateQueries({ queryKey: ['overview'] });
    router.push('/kyc');
  };

  return (
    <>
      <PageHeader
        title={`توثيق: ${k.user.name}`}
        subtitle={<><span dir="ltr">{phone(k.user.phone)}</span> · قُدّم {dateTime(k.submitted_at)} · <StatusBadge status={k.status} label={k.status_label} /></>}
        actions={k.status === 'pending' && (
          <>
            <Button variant="danger" onClick={() => setRejecting(true)}>رفض</Button>
            <Button loading={busy} onClick={async () => {
              setBusy(true);
              try { await api.post(`admin/kyc/${k.id}/approve`); toast('قُبل التوثيق: العميل الآن في المستوى 2'); done(); } catch (e) { toast(errorMessage(e), 'error'); } finally { setBusy(false); }
            }}>قبول</Button>
          </>
        )}
      />
      <div className="flex flex-col gap-4">
        {k.status === 'rejected' && <Notice tone="red">رُفض: {k.rejection_reason} ({k.reviewed_by})</Notice>}
        {k.status === 'approved' && <Notice tone="green">قُبل بواسطة {k.reviewed_by} في {dateTime(k.reviewed_at)}.</Notice>}
        <Card title="بيانات الوثيقة">
          <dl className="grid gap-y-2 text-sm sm:grid-cols-4">
            <dt className="text-muted">النوع</dt><dd>{k.id_type_label}</dd>
            <dt className="text-muted">الرقم</dt><dd dir="ltr" className="text-end sm:text-start">{k.id_number}</dd>
            <dt className="text-muted">الاسم</dt><dd>{k.full_name}</dd>
            <dt className="text-muted">الميلاد</dt><dd>{date(k.birth_date)}</dd>
            <dt className="text-muted">ملف العميل</dt><dd><Link href={`/customers/${k.user.id}`} className="text-primary">{k.user.name}</Link> (المستوى الحالي {k.user.kyc_level})</dd>
          </dl>
          <p className="mt-3 text-xs text-muted">تأكد أن الاسم وتاريخ الميلاد يطابقان الوثيقة، وأن الصورة الشخصية لنفس الشخص وهو يحمل الوثيقة نفسها.</p>
        </Card>
        <div className="grid gap-4 md:grid-cols-3">
          {[...(k.documents ?? [])].sort((a, b) => ORDER.indexOf(a.kind) - ORDER.indexOf(b.kind)).map((d) => (
            <Card key={d.id} title={d.kind_label}>
              <PrivateDocument path={`admin/kyc/${k.id}/documents/${d.id}`} mime={d.mime} alt={d.kind_label} />
            </Card>
          ))}
        </div>
      </div>
      <ReasonDialog
        open={rejecting}
        onClose={() => setRejecting(false)}
        title="رفض التوثيق"
        label="السبب (يراه العميل في التطبيق)"
        confirmLabel="رفض"
        danger
        onSubmit={async (reason) => { await api.post(`admin/kyc/${k.id}/reject`, { reason }); toast('رُفض الطلب'); done(); }}
      />
    </>
  );
}

function PrivateDocument({ path, mime, alt }: { path: string; mime: string; alt: string }) {
  const api = useApi();
  const [url, setUrl] = useState<string>();
  const [error, setError] = useState<string>();
  useEffect(() => {
    let revoke: string | undefined;
    api.blobUrl(path).then((u) => { revoke = u; setUrl(u); }).catch((e) => setError(errorMessage(e)));
    // The picture lives only in this tab's memory and is dropped on leave.
    return () => { if (revoke) URL.revokeObjectURL(revoke); };
  }, [api, path]);
  if (error) return <Notice tone="red">{error}</Notice>;
  if (!url) return <Loading />;
  return mime === 'application/pdf'
    ? <a href={url} target="_blank" rel="noreferrer" className="text-primary underline">فتح ملف PDF</a>
    : <img src={url} alt={alt} className="max-h-80 w-full rounded-xl object-contain bg-background" />;
}
