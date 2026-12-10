import { createProxyHandler } from '@/kit/server';

import { COOKIE } from '@/lib/session';

// Only the staff API (and who-am-I). Customer endpoints aren't reachable from here.
export const { GET, POST, PUT, PATCH, DELETE } = createProxyHandler({ cookie: COOKIE, allow: ['admin/', 'auth/me'] });
