import { createSessionHandlers } from '@/kit/server';

export const COOKIE = 'tb_staff_session';

export const STAFF_ROLES = ['support', 'compliance', 'finance', 'admin', 'super_admin'];

export const session = createSessionHandlers({
  cookie: COOKIE,
  allowedRoles: STAFF_ROLES,
  deniedMessage: 'هذه اللوحة لموظفي ترياق بنك فقط.',
});
