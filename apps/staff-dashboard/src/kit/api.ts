/**
 * The browser's client for the bank API. Every call goes to this app's own
 * /api/proxy, which adds the staff member's token on the server (the browser
 * never sees it). Responses are {data, meta} or {error: {code, message, details}}.
 */

export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  readonly details?: Record<string, unknown>;

  constructor(status: number, code: string, message: string, details?: Record<string, unknown>) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.details = details;
  }

  /** First message for a form field (or a detail value). */
  field(name: string): string | undefined {
    const value = this.details?.[name];
    if (Array.isArray(value)) return value.length ? String(value[0]) : undefined;
    return value === undefined || value === null ? undefined : String(value);
  }
}

export interface PageMeta {
  page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface Page<T> {
  data: T[];
  meta: PageMeta;
}

type Params = Record<string, string | number | boolean | null | undefined>;

function query(params?: Params): string {
  if (!params) return '';
  const q = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) {
    if (v !== null && v !== undefined && v !== '') q.set(k, String(v));
  }
  const s = q.toString();
  return s ? `?${s}` : '';
}

export function createApi(base = '/api/proxy') {
  async function send(method: string, path: string, body?: unknown, idempotencyKey?: string): Promise<{ data?: unknown; meta?: unknown } | null> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (idempotencyKey) headers['Idempotency-Key'] = idempotencyKey;
    let res: Response;
    try {
      res = await fetch(`${base}/${path}`, { method, headers, body: body === undefined ? undefined : JSON.stringify(body), cache: 'no-store' });
    } catch {
      throw new ApiError(0, 'network_error', 'تعذّر الاتصال بالخادم.');
    }
    if (res.status === 204) return null;
    const json = (await res.json().catch(() => null)) as { data?: unknown; meta?: unknown; error?: { code: string; message: string; details?: Record<string, unknown> } } | null;
    if (!res.ok) {
      throw new ApiError(res.status, json?.error?.code ?? 'http_error', json?.error?.message ?? 'تعذّر تنفيذ الطلب.', json?.error?.details);
    }
    return json;
  }

  return {
    async get<T>(path: string, params?: Params): Promise<T> {
      return (await send('GET', path + query(params)))!.data as T;
    },
    async page<T>(path: string, params?: Params): Promise<Page<T>> {
      return (await send('GET', path + query(params))) as Page<T>;
    },
    async post<T>(path: string, body?: unknown, idempotencyKey?: string): Promise<T> {
      return (await send('POST', path, body ?? {}, idempotencyKey))?.data as T;
    },
    async del<T>(path: string): Promise<T> {
      return (await send('DELETE', path))?.data as T;
    },
    /** A private file (identity documents): fetched with the session, shown from memory. */
    async blobUrl(path: string): Promise<string> {
      const res = await fetch(`${base}/${path}`, { cache: 'no-store' });
      if (!res.ok) throw new ApiError(res.status, 'http_error', 'تعذّر فتح الملف.');
      return URL.createObjectURL(await res.blob());
    },
  };
}

export type Api = ReturnType<typeof createApi>;
