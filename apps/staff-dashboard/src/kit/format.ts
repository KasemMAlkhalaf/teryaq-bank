/** Formatting for the staff dashboard (Arabic UI, Western digits like the apps). */

/** 189000000 minor units → "1,890,000 ل.س" (whole pounds). */
export function syp(minor: number | null | undefined): string {
  if (minor === null || minor === undefined) return '—';
  return `${Math.round(minor / 100).toLocaleString('en-US')} ل.س`;
}

/** Compact for chart axes: 1,500,000 → "1.5M". */
export function compactSyp(minor: number): string {
  const pounds = minor / 100;
  if (Math.abs(pounds) >= 1_000_000) return `${+(pounds / 1_000_000).toFixed(1)}M`;
  if (Math.abs(pounds) >= 10_000) return `${Math.round(pounds / 1000)}K`;
  return Math.round(pounds).toLocaleString('en-US');
}

/** Whole pounds typed in a form → minor units for the API. */
export function poundsToMinor(input: string): number | null {
  const digits = input.replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d))).replace(/[^\d]/g, '');
  return digits === '' ? null : Number(digits) * 100;
}

const DAMASCUS = 'Asia/Damascus';

export function date(iso: string | null | undefined): string {
  if (!iso) return '—';
  return new Date(iso).toLocaleDateString('en-GB', { timeZone: DAMASCUS, day: '2-digit', month: '2-digit', year: 'numeric' });
}

export function dateTime(iso: string | null | undefined): string {
  if (!iso) return '—';
  return new Date(iso).toLocaleString('en-GB', { timeZone: DAMASCUS, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false });
}

/** +963933123456 → 0933 123 456 */
export function phone(e164: string | null | undefined): string {
  const m = /^\+963(9\d{2})(\d{3})(\d{3})$/.exec(e164 ?? '');
  return m ? `0${m[1]} ${m[2]} ${m[3]}` : (e164 ?? '');
}

export function percent(ratio: number): string {
  return `${Math.round(ratio * 1000) / 10}%`;
}

/** "700000000112" -> "7000 0000 0112"; bank accounts (SYS-…) unchanged. */
export function walletNumber(n: string | null | undefined): string {
  return n && /^\d{12}$/.test(n) ? `${n.slice(0, 4)} ${n.slice(4, 8)} ${n.slice(8)}` : (n ?? '');
}

/** A fresh Idempotency-Key for one staff action that moves money. */
export function newKey(): string {
  return crypto.randomUUID();
}
