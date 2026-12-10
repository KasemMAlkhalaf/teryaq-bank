import { strict as assert } from 'node:assert';
import { beforeEach, test } from 'node:test';

import { createProxyHandler, createSessionHandlers } from './server.ts';

const calls: { url: string; init?: RequestInit }[] = [];
let reply: (url: string) => Response;

beforeEach(() => {
  calls.length = 0;
  globalThis.fetch = (async (url: string, init?: RequestInit) => {
    calls.push({ url: String(url), init });
    return reply(String(url));
  }) as typeof fetch;
});

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
const session = createSessionHandlers({ cookie: 'tb_staff_session', allowedRoles: ['compliance', 'admin'], deniedMessage: 'للموظفين فقط' });
const req = (path: string, body?: unknown, headers: Record<string, string> = {}) =>
  new Request(`http://localhost:3010${path}`, {
    method: body === undefined ? 'GET' : 'POST',
    headers: { host: 'localhost:3010', origin: 'http://localhost:3010', 'content-type': 'application/json', ...headers },
    body: body === undefined ? undefined : JSON.stringify(body),
  });

test('step 1 passes the challenge through and sets no cookie', async () => {
  reply = () => json({ data: { challenge_id: 'c1', sent_to: '•••• ••• 002', message: 'أرسلنا رمز الدخول' }, meta: { dev_code: '123456' } }, 202);
  const res = await session.POST(req('/api/session', { phone: '0999000002', password: 'x' }));
  assert.equal(res.status, 202);
  assert.equal(res.headers.get('set-cookie'), null);
  assert.equal((await res.json()).data.challenge_id, 'c1');
  assert.ok(calls[0].url.endsWith('/auth/login'));
});

test('step 2 keeps the token in an httpOnly strict cookie, never in the body', async () => {
  reply = () => json({ data: { user: { id: 2, name: 'امتثال', phone: '+963999000002', roles: ['compliance'] }, token: 'secret-token', expires_in_minutes: 720 } });
  const res = await session.VERIFY(req('/api/session/verify', { challenge_id: 'c1', code: '123456' }));
  assert.equal(res.status, 200);
  const cookie = res.headers.get('set-cookie') ?? '';
  assert.match(cookie, /^tb_staff_session=secret-token;/);
  assert.match(cookie, /HttpOnly/);
  assert.match(cookie, /SameSite=Strict/);
  assert.match(cookie, /Max-Age=43200/);
  assert.ok(!(await res.text()).includes('secret-token'));
});

test('a customer is refused and the token they got is revoked at once', async () => {
  reply = (url) => (url.endsWith('/auth/logout') ? new Response(null, { status: 204 }) : json({ data: { user: { id: 9, name: 'زبون', phone: '+963999000011', roles: ['customer', 'agent'] }, token: 'cust-token', expires_in_minutes: 720 } }));
  const res = await session.VERIFY(req('/api/session/verify', { challenge_id: 'c1', code: '123456' }));
  assert.equal(res.status, 403);
  assert.equal(res.headers.get('set-cookie'), null);
  const logout = calls.find((c) => c.url.endsWith('/auth/logout'));
  assert.ok(logout);
  assert.equal(new Headers(logout!.init!.headers).get('authorization'), 'Bearer cust-token');
});

test('sign-in from another site is refused before reaching the API', async () => {
  reply = () => json({});
  const res = await session.POST(req('/api/session', { phone: 'x', password: 'y' }, { origin: 'https://evil.example' }));
  assert.equal(res.status, 403);
  assert.equal(calls.length, 0);
});

const proxy = createProxyHandler({ cookie: 'tb_staff_session', allow: ['admin/', 'auth/me'] });
const ctx = (path: string) => ({ params: Promise.resolve({ path: path.split('/') }) });

test('the proxy forwards only staff API paths, with the cookie token', async () => {
  reply = () => json({ data: [] });
  const ok = await proxy.GET(req('/api/proxy/admin/kyc', undefined, { cookie: 'tb_staff_session=tok' }), ctx('admin/kyc'));
  assert.equal(ok.status, 200);
  assert.equal(new Headers(calls[0].init!.headers).get('authorization'), 'Bearer tok');

  for (const path of ['wallet', 'transfers', 'admin/../wallet', 'merchant-api/payments']) {
    const res = await proxy.GET(req(`/api/proxy/${path}`), ctx(path));
    assert.equal(res.status, 404, path);
  }
  assert.equal(calls.length, 1);
});

test('a 401 from the API ends the dashboard session', async () => {
  reply = () => json({ error: { code: 'unauthenticated' } }, 401);
  const res = await proxy.GET(req('/api/proxy/admin/overview', undefined, { cookie: 'tb_staff_session=old' }), ctx('admin/overview'));
  assert.equal(res.status, 401);
  assert.match(res.headers.get('set-cookie') ?? '', /tb_staff_session=; .*Max-Age=0/);
});
