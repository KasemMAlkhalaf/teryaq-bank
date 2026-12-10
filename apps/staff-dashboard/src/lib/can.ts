'use client';

import { useSession } from '@/kit/shell';

import { permissionsFor, type Permission } from './permissions';

/** can('kyc.review') for the signed-in staff member (presentation only). */
export function useCan(): (p: Permission) => boolean {
  const session = useSession();
  const perms = permissionsFor(session.data?.roles);
  return (p) => perms.has(p);
}
