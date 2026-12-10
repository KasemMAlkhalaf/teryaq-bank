'use client';

import { ApiError, createApi, type Api } from './api';
import Link from 'next/link';
import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useId,
  useRef,
  useState,
  type ButtonHTMLAttributes,
  type InputHTMLAttributes,
  type ReactNode,
  type SelectHTMLAttributes,
  type TextareaHTMLAttributes,
} from 'react';

/* ------------------------------------------------------------------ api */

/** The browser talks to this app's own /api/proxy, which adds the session token. */
const ApiContext = createContext<Api | null>(null);

export function ApiProvider({ children }: { children: ReactNode }) {
  const [api] = useState(() => createApi('/api/proxy'));
  return <ApiContext.Provider value={api}>{children}</ApiContext.Provider>;
}

export function useApi(): Api {
  const api = useContext(ApiContext);
  if (!api) throw new Error('useApi() outside <ApiProvider>');
  return api;
}

/** A user-safe message for any error (API messages are Arabic already). */
export function errorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    const first = error.details ? Object.values(error.details).flat()[0] : undefined;
    return error.code === 'validation_failed' && typeof first === 'string' ? first : error.message;
  }
  return 'حدث خطأ غير متوقع.';
}

export function fieldError(error: unknown, name: string): string | undefined {
  return error instanceof ApiError ? error.field(name) : undefined;
}

/* --------------------------------------------------------------- toasts */

type Toast = { id: number; text: string; tone: 'ok' | 'error' };
const ToastContext = createContext<(text: string, tone?: Toast['tone']) => void>(() => {});

export function ToastProvider({ children }: { children: ReactNode }) {
  const [toasts, setToasts] = useState<Toast[]>([]);
  const show = useCallback((text: string, tone: Toast['tone'] = 'ok') => {
    const id = Date.now() + Math.random();
    setToasts((t) => [...t, { id, text, tone }]);
    setTimeout(() => setToasts((t) => t.filter((x) => x.id !== id)), 4000);
  }, []);
  return (
    <ToastContext.Provider value={show}>
      {children}
      <div aria-live="polite" className="pointer-events-none fixed inset-x-0 bottom-4 z-50 flex flex-col items-center gap-2 px-4">
        {toasts.map((t) => (
          <div key={t.id} className={`pointer-events-auto rounded-xl px-4 py-3 text-sm font-semibold text-white shadow-lg ${t.tone === 'ok' ? 'bg-primary-dark' : 'bg-danger'}`}>
            {t.text}
          </div>
        ))}
      </div>
    </ToastContext.Provider>
  );
}

export const useToast = () => useContext(ToastContext);

/* ------------------------------------------------------------ elements */

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & {
  variant?: 'primary' | 'secondary' | 'danger' | 'ghost';
  size?: 'sm' | 'md';
  loading?: boolean;
};

export function Button({ variant = 'primary', size = 'md', loading, className = '', children, disabled, ...rest }: ButtonProps) {
  const styles = {
    primary: 'bg-primary text-white hover:bg-primary-dark',
    secondary: 'border border-line bg-surface text-ink hover:bg-background',
    danger: 'bg-danger text-white hover:opacity-90',
    ghost: 'text-primary hover:bg-background',
  }[variant];
  const sizes = size === 'sm' ? 'h-8 px-3 text-sm' : 'h-10 px-4';
  return (
    <button
      type="button"
      {...rest}
      disabled={disabled || loading}
      className={`inline-flex items-center justify-center gap-2 rounded-xl font-semibold transition disabled:cursor-not-allowed disabled:opacity-50 ${styles} ${sizes} ${className}`}
    >
      {loading && <span aria-hidden className="size-4 animate-spin rounded-full border-2 border-current border-t-transparent" />}
      {children}
    </button>
  );
}

export function ButtonLink({ href, children, variant = 'primary' }: { href: string; children: ReactNode; variant?: 'primary' | 'secondary' }) {
  return (
    <Link
      href={href}
      className={`inline-flex h-10 items-center justify-center rounded-xl px-4 font-semibold ${variant === 'primary' ? 'bg-primary text-white hover:bg-primary-dark' : 'border border-line bg-surface hover:bg-background'}`}
    >
      {children}
    </Link>
  );
}

export function Card({ children, className = '', title, actions }: { children: ReactNode; className?: string; title?: ReactNode; actions?: ReactNode }) {
  return (
    <section className={`rounded-2xl border border-line bg-surface p-4 ${className}`}>
      {(title || actions) && (
        <header className="mb-3 flex flex-wrap items-center justify-between gap-2">
          {title && <h2 className="text-base font-bold">{title}</h2>}
          {actions}
        </header>
      )}
      {children}
    </section>
  );
}

export function PageHeader({ title, subtitle, actions }: { title: ReactNode; subtitle?: ReactNode; actions?: ReactNode }) {
  return (
    <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 className="text-2xl font-extrabold">{title}</h1>
        {subtitle && <p className="mt-1 text-sm text-muted">{subtitle}</p>}
      </div>
      {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
    </div>
  );
}

/** A headline number. [hint] explains or compares it. */
export function Stat({ label, value, hint, tone }: { label: string; value: ReactNode; hint?: ReactNode; tone?: 'warn' }) {
  return (
    <div className="rounded-2xl border border-line bg-surface p-4">
      <p className="text-sm text-muted">{label}</p>
      <p className={`mt-1 text-2xl font-extrabold ${tone === 'warn' ? 'text-danger' : 'text-ink'}`}>{value}</p>
      {hint && <p className="mt-1 text-xs text-muted">{hint}</p>}
    </div>
  );
}

const TONES = {
  green: 'bg-emerald-50 text-primary',
  amber: 'bg-amber-50 text-amber-800',
  red: 'bg-red-50 text-danger',
  gray: 'bg-slate-100 text-muted',
  blue: 'bg-sky-50 text-sky-800',
} as const;

export type Tone = keyof typeof TONES;

export function Badge({ tone = 'gray', children }: { tone?: Tone; children: ReactNode }) {
  return <span className={`inline-flex items-center rounded-lg px-2 py-0.5 text-xs font-bold ${TONES[tone]}`}>{children}</span>;
}

/** One colour language for every status (accounts, reviews, alerts, requests). */
export function statusTone(status: string): Tone {
  if (['active', 'approved', 'accepted', 'delivered', 'completed', 'paid', 'cleared', 'succeeded'].includes(status)) return 'green';
  if (['pending', 'pending_review', 'draft', 'confirmed', 'processing', 'paused', 'inactive', 'open', 'requires_payment', 'medium'].includes(status)) return 'amber';
  if (['rejected', 'suspended', 'cancelled', 'blocked', 'failed', 'frozen', 'escalated', 'closed', 'high'].includes(status)) return 'red';
  if (['shipped'].includes(status)) return 'blue';
  return 'gray';
}

export function StatusBadge({ status, label }: { status: string; label: string }) {
  return <Badge tone={statusTone(status)}>{label}</Badge>;
}

/* --------------------------------------------------------------- forms */

export function Field({ label, error, hint, children }: { label: string; error?: string; hint?: string; children: (id: string) => ReactNode }) {
  const id = useId();
  return (
    <div className="flex flex-col gap-1">
      <label htmlFor={id} className="text-sm font-semibold">{label}</label>
      {children(id)}
      {hint && !error && <p className="text-xs text-muted">{hint}</p>}
      {error && <p role="alert" className="text-xs font-semibold text-danger">{error}</p>}
    </div>
  );
}

const control = 'w-full rounded-xl border border-line bg-surface px-3 py-2 outline-none focus:border-primary disabled:bg-background';

export function Input(props: InputHTMLAttributes<HTMLInputElement>) {
  return <input {...props} className={`${control} h-10 ${props.className ?? ''}`} />;
}

export function Select(props: SelectHTMLAttributes<HTMLSelectElement>) {
  return <select {...props} className={`${control} h-10 ${props.className ?? ''}`} />;
}

export function Textarea(props: TextareaHTMLAttributes<HTMLTextAreaElement>) {
  return <textarea rows={3} {...props} className={`${control} ${props.className ?? ''}`} />;
}

/* ------------------------------------------------------------- tables */

export interface Column<T> {
  header: string;
  cell: (row: T) => ReactNode;
  className?: string;
}

/** A plain, accessible table that scrolls sideways on phones. */
export function DataTable<T>({ columns, rows, rowKey, empty = 'لا توجد بيانات.', onRowClick }: {
  columns: Column<T>[];
  rows: T[];
  rowKey: (row: T) => string | number;
  empty?: string;
  onRowClick?: (row: T) => void;
}) {
  if (rows.length === 0) return <p className="py-8 text-center text-muted">{empty}</p>;
  return (
    <div className="-mx-4 overflow-x-auto px-4">
      <table className="w-full min-w-[560px] border-separate border-spacing-0 text-sm">
        <thead>
          <tr>
            {columns.map((c) => (
              <th key={c.header} scope="col" className={`border-b border-line px-3 py-2 text-start font-semibold text-muted ${c.className ?? ''}`}>{c.header}</th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr
              key={rowKey(row)}
              onClick={onRowClick ? () => onRowClick(row) : undefined}
              className={onRowClick ? 'cursor-pointer hover:bg-background' : undefined}
            >
              {columns.map((c) => (
                <td key={c.header} className={`border-b border-line px-3 py-2 align-middle ${c.className ?? ''}`}>{c.cell(row)}</td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

export function Pagination({ page, lastPage, onChange }: { page: number; lastPage: number; onChange: (page: number) => void }) {
  if (lastPage <= 1) return null;
  return (
    <nav aria-label="الصفحات" className="mt-4 flex items-center justify-center gap-3 text-sm">
      <Button variant="secondary" size="sm" disabled={page <= 1} onClick={() => onChange(page - 1)}>السابق</Button>
      <span>صفحة {page} من {lastPage}</span>
      <Button variant="secondary" size="sm" disabled={page >= lastPage} onClick={() => onChange(page + 1)}>التالي</Button>
    </nav>
  );
}

/** Filter tabs (status etc.); counts optional. */
export function Tabs<V extends string>({ value, options, onChange }: { value: V; options: { value: V; label: string; count?: number }[]; onChange: (v: V) => void }) {
  return (
    <div role="tablist" className="mb-4 flex flex-wrap gap-2">
      {options.map((o) => (
        <button
          key={o.value}
          role="tab"
          type="button"
          aria-selected={o.value === value}
          onClick={() => onChange(o.value)}
          className={`rounded-xl px-3 py-1.5 text-sm font-semibold ${o.value === value ? 'bg-primary text-white' : 'border border-line bg-surface hover:bg-background'}`}
        >
          {o.label}
          {o.count !== undefined && <span className="ms-1 opacity-75">({o.count})</span>}
        </button>
      ))}
    </div>
  );
}

/* ------------------------------------------------------- states, dialog */

export function Loading() {
  return (
    <div role="status" className="flex justify-center py-12">
      <span className="size-8 animate-spin rounded-full border-4 border-primary border-t-transparent" />
      <span className="sr-only">جارٍ التحميل</span>
    </div>
  );
}

export function ErrorBox({ error, retry }: { error: unknown; retry?: () => void }) {
  return (
    <div role="alert" className="rounded-2xl bg-red-50 p-4 text-danger">
      <p className="font-semibold">{errorMessage(error)}</p>
      {retry && <Button variant="secondary" size="sm" className="mt-2" onClick={retry}>إعادة المحاولة</Button>}
    </div>
  );
}

export function Notice({ children, tone = 'amber' }: { children: ReactNode; tone?: 'amber' | 'green' | 'red' }) {
  const styles = { amber: 'bg-amber-50 text-amber-900', green: 'bg-emerald-50 text-primary-dark', red: 'bg-red-50 text-danger' }[tone];
  return <div className={`rounded-xl p-3 text-sm ${styles}`}>{children}</div>;
}

/** A modal on the native <dialog> (focus trap and Esc for free). */
export function Dialog({ open, onClose, title, children }: { open: boolean; onClose: () => void; title: string; children: ReactNode }) {
  const ref = useRef<HTMLDialogElement>(null);
  useEffect(() => {
    const d = ref.current;
    if (!d) return;
    if (open && !d.open) d.showModal();
    if (!open && d.open) d.close();
  }, [open]);
  return (
    <dialog ref={ref} onClose={onClose} className="m-auto w-[min(92vw,520px)] rounded-2xl p-0 backdrop:bg-black/40">
      <div className="p-5">
        <h2 className="mb-4 text-lg font-extrabold">{title}</h2>
        {children}
      </div>
    </dialog>
  );
}

/**
 * Asks for a reason (rejecting, suspending, cancelling) and calls [onSubmit].
 * The reason is shown to the person affected, so it's required.
 */
export function ReasonDialog({ open, onClose, title, label = 'السبب', confirmLabel, danger, onSubmit }: {
  open: boolean;
  onClose: () => void;
  title: string;
  label?: string;
  confirmLabel: string;
  danger?: boolean;
  onSubmit: (reason: string) => Promise<unknown>;
}) {
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string>();
  return (
    <Dialog open={open} onClose={onClose} title={title}>
      <form
        onSubmit={async (e) => {
          e.preventDefault();
          setBusy(true);
          setError(undefined);
          try {
            await onSubmit(reason.trim());
            setReason('');
            onClose();
          } catch (err) {
            setError(errorMessage(err));
          } finally {
            setBusy(false);
          }
        }}
        className="flex flex-col gap-3"
      >
        <Field label={label} error={error}>{(id) => <Textarea id={id} value={reason} onChange={(e) => setReason(e.target.value)} required minLength={3} autoFocus />}</Field>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>رجوع</Button>
          <Button type="submit" variant={danger ? 'danger' : 'primary'} loading={busy}>{confirmLabel}</Button>
        </div>
      </form>
    </Dialog>
  );
}
