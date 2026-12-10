'use client';

import { QueryCache, QueryClient, QueryClientProvider, useQuery, useQueryClient } from '@tanstack/react-query';
import Link from 'next/link';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { Suspense, useEffect, useState, type ReactNode } from 'react';

import { ApiError } from './api';
import { phone } from './format';
import { ApiProvider, Button, Field, Input, Loading, Notice, ToastProvider } from './ui';

export interface SessionUser {
  id: number;
  name: string;
  phone: string;
  roles?: string[];
}

/** Query client, API client and toasts. A 401 anywhere sends the user to sign in. */
export function DashboardProviders({ children }: { children: ReactNode }) {
  const [client] = useState(
    () =>
      new QueryClient({
        queryCache: new QueryCache({
          onError: (error) => {
            if (error instanceof ApiError && error.status === 401 && !location.pathname.startsWith('/login')) {
              location.href = `/login?next=${encodeURIComponent(location.pathname)}`;
            }
          },
        }),
        defaultOptions: {
          queries: { staleTime: 15_000, retry: (count, e) => !(e instanceof ApiError && e.status < 500) && count < 2 },
        },
      }),
  );
  return (
    <QueryClientProvider client={client}>
      <ApiProvider>
        <ToastProvider>{children}</ToastProvider>
      </ApiProvider>
    </QueryClientProvider>
  );
}

export function useSession() {
  return useQuery({
    queryKey: ['session'],
    queryFn: async (): Promise<SessionUser | null> => {
      const res = await fetch('/api/session', { cache: 'no-store' });
      return ((await res.json()) as { user: SessionUser | null }).user;
    },
    staleTime: 60_000,
  });
}

export interface NavItem {
  href: string;
  label: string;
  badge?: number;
  group?: string;
}

/** Sidebar (right, RTL) + top bar. Signed-out visitors go to /login; on phones the sidebar folds into a menu. */
export function Shell({ nav, children }: { nav: NavItem[]; children: ReactNode }) {
  const session = useSession();
  const router = useRouter();
  const pathname = usePathname();
  const queryClient = useQueryClient();
  const [open, setOpen] = useState(false);
  const signedOut = !session.isPending && !session.data;

  useEffect(() => {
    if (signedOut) router.replace(`/login?next=${encodeURIComponent(pathname)}`);
  }, [signedOut, router, pathname]);

  if (!session.data) return <Loading />;
  const user = session.data;

  async function signOut() {
    await fetch('/api/session', { method: 'DELETE' });
    queryClient.clear();
    router.replace('/login');
  }

  const isActive = (href: string) => (href === '/' ? pathname === '/' : pathname.startsWith(href));
  let lastGroup: string | undefined;

  return (
    <div className="min-h-dvh lg:grid lg:grid-cols-[250px_1fr]">
      <aside className={`${open ? 'block' : 'hidden'} border-line bg-surface lg:block lg:min-h-dvh lg:border-e`}>
        <div className="hidden items-center gap-2 border-b border-line p-4 lg:flex">
          <img src="/logo.png" alt="" className="size-9 rounded-xl object-contain" />
          <div>
            <p className="font-extrabold">ترياق بنك</p>
            <p className="text-xs text-muted">لوحة الموظفين</p>
          </div>
        </div>
        <nav aria-label="القائمة" className="flex flex-col gap-1 p-3">
          {nav.map((item) => {
            const heading = item.group && item.group !== lastGroup ? item.group : undefined;
            lastGroup = item.group ?? lastGroup;
            return (
              <div key={item.href}>
                {heading && <p className="mt-3 px-3 pb-1 text-xs font-bold text-muted">{heading}</p>}
                <Link
                  href={item.href}
                  onClick={() => setOpen(false)}
                  aria-current={isActive(item.href) ? 'page' : undefined}
                  className={`flex items-center justify-between rounded-xl px-3 py-2 font-semibold ${isActive(item.href) ? 'bg-primary text-white' : 'hover:bg-background'}`}
                >
                  {item.label}
                  {!!item.badge && <span className={`rounded-lg px-2 text-xs ${isActive(item.href) ? 'bg-white/20' : 'bg-amber-100 text-amber-900'}`}>{item.badge}</span>}
                </Link>
              </div>
            );
          })}
        </nav>
      </aside>
      <div className="min-w-0">
        <header className="sticky top-0 z-10 flex items-center gap-3 border-b border-line bg-surface/95 px-4 py-3 backdrop-blur">
          <button type="button" className="rounded-lg border border-line px-3 py-1.5 lg:hidden" aria-expanded={open} onClick={() => setOpen(!open)}>
            القائمة
          </button>
          <div className="min-w-0 flex-1" />
          <div className="hidden text-end text-sm sm:block">
            <p className="font-semibold">{user.name}</p>
            <p className="text-xs text-muted" dir="ltr">{phone(user.phone)}</p>
          </div>
          <Button variant="secondary" size="sm" onClick={signOut}>خروج</Button>
        </header>
        <main className="mx-auto max-w-6xl p-4 lg:p-6">{children}</main>
      </div>
    </div>
  );
}

/** Sign-in: password, then the SMS code sent to the staff member's phone. */
export function LoginForm() {
  return (
    <Suspense fallback={<Loading />}>
      <LoginInner />
    </Suspense>
  );
}

interface Challenge {
  challenge_id: string;
  sent_to: string;
  message: string;
}

function LoginInner() {
  const router = useRouter();
  const params = useSearchParams();
  const queryClient = useQueryClient();
  const [phoneValue, setPhone] = useState('');
  const [password, setPassword] = useState('');
  const [challenge, setChallenge] = useState<Challenge | null>(null);
  const [code, setCode] = useState('');
  const [error, setError] = useState<string>();
  const [busy, setBusy] = useState(false);

  async function post(path: string, body: unknown) {
    const res = await fetch(path, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    return { ok: res.ok, body: (await res.json()) as { data?: Challenge; meta?: { dev_code?: string }; user?: SessionUser; error?: { message: string } } };
  }

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(undefined);
    try {
      if (!challenge) {
        const r = await post('/api/session', { phone: phoneValue, password });
        if (!r.ok || !r.body.data) return setError(r.body.error?.message ?? 'تعذّر تسجيل الدخول.');
        setChallenge(r.body.data);
        if (r.body.meta?.dev_code) setCode(r.body.meta.dev_code); // local development only
        return;
      }
      const r = await post('/api/session/verify', { challenge_id: challenge.challenge_id, code });
      if (!r.ok || !r.body.user) return setError(r.body.error?.message ?? 'تعذّر تسجيل الدخول.');
      queryClient.setQueryData(['session'], r.body.user);
      const next = params.get('next');
      // Only same-site paths: no open redirect.
      router.replace(next && next.startsWith('/') && !next.startsWith('//') ? next : '/');
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="grid min-h-dvh place-items-center p-4">
      <form onSubmit={submit} className="w-full max-w-sm rounded-2xl border border-line bg-surface p-6">
        <img src="/logo.png" alt="" className="mx-auto mb-3 size-14 object-contain" />
        <h1 className="text-center text-2xl font-extrabold">ترياق بنك</h1>
        <p className="mb-5 text-center text-muted">لوحة الموظفين</p>
        <div className="flex flex-col gap-3">
          {error && <Notice tone="red">{error}</Notice>}
          {!challenge ? (
            <>
              <Field label="رقم الموبايل">{(id) => <Input id={id} dir="ltr" inputMode="tel" autoComplete="username" value={phoneValue} onChange={(e) => setPhone(e.target.value)} placeholder="09XX XXX XXX" required />}</Field>
              <Field label="كلمة المرور">{(id) => <Input id={id} dir="ltr" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} required />}</Field>
              <Button type="submit" loading={busy} className="mt-2">متابعة</Button>
            </>
          ) : (
            <>
              <Notice tone="green">{challenge.message} (الرقم المنتهي بـ <span dir="ltr">{challenge.sent_to.slice(-3)}</span>)</Notice>
              <Field label="رمز التحقق">{(id) => <Input id={id} dir="ltr" inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={code} onChange={(e) => setCode(e.target.value)} required autoFocus />}</Field>
              <Button type="submit" loading={busy} className="mt-2">دخول</Button>
              <Button type="button" variant="secondary" onClick={() => { setChallenge(null); setCode(''); }}>رجوع</Button>
            </>
          )}
          <p className="text-center text-xs text-muted">للموظفين فقط. كل دخول وكل اطلاع على بيانات العملاء يُسجَّل.</p>
        </div>
      </form>
    </main>
  );
}
