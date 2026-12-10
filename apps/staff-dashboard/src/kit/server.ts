/**
 * The staff dashboard's backend-for-frontend (same design as Teryaq Market's
 * dashboards, ADR-11), as Next.js route handlers.
 *
 * - Signing in is the bank's two steps: POST /api/session {phone, password}
 *   opens a challenge (an SMS code goes to the staff member's phone); POST
 *   /api/session/verify {challenge_id, code} completes it. Only then does a
 *   token exist, and it goes straight into an httpOnly, SameSite=Strict
 *   cookie (Secure in production): page scripts can never read it.
 * - Customers and agents are refused: the token they'd get is revoked at once.
 * - /api/proxy/... forwards only an allow-list of API paths, refuses writes
 *   from other origins, and ends the session when the API answers 401.
 */

const API_URL = (process.env.API_URL ?? 'http://127.0.0.1:8200/api/v1').replace(/\/+$/, '');

export interface SessionConfig {
  cookie: string;
  /** Roles allowed to sign in. */
  allowedRoles: string[];
  deniedMessage: string;
}

interface ApiUser {
  id: number;
  name: string;
  phone: string;
  roles?: string[];
}

function json(body: unknown, status = 200, headers: Record<string, string> = {}): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store', ...headers },
  });
}

export function readCookie(request: Request, name: string): string | undefined {
  const header = request.headers.get('cookie') ?? '';
  for (const part of header.split(';')) {
    const [key, ...rest] = part.trim().split('=');
    if (key === name) return decodeURIComponent(rest.join('='));
  }
  return undefined;
}

export function setCookie(name: string, value: string, maxAgeSeconds: number): string {
  const secure = process.env.NODE_ENV === 'production' ? '; Secure' : '';
  return `${name}=${encodeURIComponent(value)}; Path=/; HttpOnly; SameSite=Strict; Max-Age=${maxAgeSeconds}${secure}`;
}

/** Writes must come from this app's own pages (defence in depth with SameSite). */
export function sameOrigin(request: Request): boolean {
  const origin = request.headers.get('origin');
  const host = request.headers.get('host');
  if (!origin) return request.headers.get('sec-fetch-site') === 'same-origin';
  try {
    return new URL(origin).host === host;
  } catch {
    return false;
  }
}

async function apiPost(path: string, body: unknown, request: Request): Promise<{ status: number; body: any }> {
  const res = await fetch(`${API_URL}/${path}`, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'User-Agent': 'teryaq-bank-staff-dashboard',
      // The API rate-limits sign-in per client address.
      'X-Forwarded-For': request.headers.get('x-forwarded-for') ?? '',
    },
    body: JSON.stringify(body),
  });
  return { status: res.status, body: await res.json().catch(() => null) };
}

async function readBody(request: Request): Promise<Record<string, string> | null> {
  try {
    return (await request.json()) as Record<string, string>;
  } catch {
    return null;
  }
}

const invalid = () => json({ error: { code: 'validation_failed', message: 'البيانات المدخلة غير صحيحة.' } }, 422);
const foreign = () => json({ error: { code: 'forbidden', message: 'طلب غير مسموح.' } }, 403);

/** /api/session: GET who am I, POST step 1 (password), DELETE sign out. */
export function createSessionHandlers(config: SessionConfig) {
  const allowed = (user: ApiUser) => (user.roles ?? []).some((r) => config.allowedRoles.includes(r));

  async function GET(request: Request): Promise<Response> {
    const token = readCookie(request, config.cookie);
    if (!token) return json({ user: null });
    const res = await fetch(`${API_URL}/auth/me`, { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` }, cache: 'no-store' });
    if (!res.ok) return json({ user: null }, 200, { 'Set-Cookie': setCookie(config.cookie, '', 0) });
    const user = ((await res.json()) as { data: ApiUser }).data;
    return json({ user: allowed(user) ? user : null });
  }

  /** Step 1: the password. Returns the challenge (and, in local development only, the API's dev_code). */
  async function POST(request: Request): Promise<Response> {
    if (!sameOrigin(request)) return foreign();
    const body = await readBody(request);
    if (!body) return invalid();
    const res = await apiPost('auth/login', { phone: body.phone ?? '', password: body.password ?? '' }, request);
    return json(res.body ?? { error: { code: 'http_error', message: 'تعذّر تسجيل الدخول.' } }, res.status || 500);
  }

  async function DELETE(request: Request): Promise<Response> {
    const token = readCookie(request, config.cookie);
    if (token) {
      await fetch(`${API_URL}/auth/logout`, { method: 'POST', headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } }).catch(() => {});
    }
    return json({ user: null }, 200, { 'Set-Cookie': setCookie(config.cookie, '', 0) });
  }

  /** /api/session/verify — step 2: the SMS code. The token goes into the cookie, never to the page. */
  async function VERIFY(request: Request): Promise<Response> {
    if (!sameOrigin(request)) return foreign();
    const body = await readBody(request);
    if (!body) return invalid();
    const res = await apiPost('auth/login/verify', { challenge_id: body.challenge_id ?? '', code: body.code ?? '' }, request);
    const data = res.body?.data as { user: ApiUser; token: string; expires_in_minutes: number | null } | undefined;
    if (res.status !== 200 || !data) return json(res.body ?? { error: { code: 'http_error', message: 'تعذّر تسجيل الدخول.' } }, res.status || 500);

    if (!allowed(data.user)) {
      await fetch(`${API_URL}/auth/logout`, { method: 'POST', headers: { Accept: 'application/json', Authorization: `Bearer ${data.token}` } }).catch(() => {});
      return json({ error: { code: 'forbidden', message: config.deniedMessage } }, 403);
    }
    const maxAge = (data.expires_in_minutes ?? 720) * 60;
    return json({ user: data.user }, 200, { 'Set-Cookie': setCookie(config.cookie, data.token, maxAge) });
  }

  return { GET, POST, DELETE, VERIFY };
}

export interface ProxyConfig {
  cookie: string;
  /** API path prefixes this dashboard may reach (the API checks permissions anyway). */
  allow: string[];
}

const FORWARDED_REQUEST_HEADERS = ['content-type', 'idempotency-key', 'accept-language'];
const FORWARDED_RESPONSE_HEADERS = ['content-type', 'content-disposition', 'retry-after', 'cache-control', 'x-content-type-options'];

/** /api/proxy/[...path] → the API, with the session token attached. */
export function createProxyHandler(config: ProxyConfig) {
  async function handler(request: Request, context: { params: Promise<{ path: string[] }> }): Promise<Response> {
    const { path } = await context.params;
    const target = path.map(encodeURIComponent).join('/');
    if (path.some((p) => p === '..' || p === '.') || !config.allow.some((prefix) => target === prefix || target.startsWith(prefix))) {
      return json({ error: { code: 'not_found', message: 'العنصر المطلوب غير موجود.' } }, 404);
    }
    if (request.method !== 'GET' && request.method !== 'HEAD' && !sameOrigin(request)) return foreign();

    const headers: Record<string, string> = { Accept: 'application/json', 'Accept-Language': 'ar' };
    for (const name of FORWARDED_REQUEST_HEADERS) {
      const value = request.headers.get(name);
      if (value) headers[name] = value;
    }
    const token = readCookie(request, config.cookie);
    if (token) headers.Authorization = `Bearer ${token}`;

    const search = new URL(request.url).search;
    const upstream = await fetch(`${API_URL}/${target}${search}`, {
      method: request.method,
      headers,
      body: request.method === 'GET' || request.method === 'HEAD' ? undefined : await request.arrayBuffer(),
      redirect: 'manual',
      cache: 'no-store',
    });

    const out = new Headers({ 'Cache-Control': 'no-store' });
    for (const name of FORWARDED_RESPONSE_HEADERS) {
      const value = upstream.headers.get(name);
      if (value) out.set(name, value);
    }
    if (upstream.status === 401) out.append('Set-Cookie', setCookie(config.cookie, '', 0));

    return new Response(upstream.status === 204 ? null : upstream.body, { status: upstream.status, headers: out });
  }

  return { GET: handler, POST: handler, PUT: handler, PATCH: handler, DELETE: handler };
}
