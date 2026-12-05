import app from 'flarum/forum/app';

export function t(key: string, params: Record<string, any> = {}): any {
  return app.translator.trans(`ernestdefoe-herald.forum.${key}`, params);
}

/**
 * Herald's staff API. Mailings and subscribers are JSON:API resources
 * (herald-mailings, herald-subscribers); every action on them (send, test,
 * count, preview…) is an endpoint of those resources that answers plain JSON.
 *
 * Pages call it with Herald's short paths ('/mailings/12', '/count'…). Reads
 * and writes of the resources themselves are sent as JSON:API documents and
 * their answers flattened to `{ data: {id, …attributes} }` or
 * `{ data: [...], total, perPage }`, so the pages read one shape.
 */
export function api<T = any>(method: string, path: string, body?: any): Promise<T> {
  const [route, search = ''] = path.split('?');
  const query = new URLSearchParams(search);
  const resource = route.startsWith('/subscribers') ? 'herald-subscribers' : 'herald-mailings';
  const rest = route.replace(/^\/(mailings|subscribers)/, '');
  const crud = /^\/(mailings|subscribers)(\/\d+)?$/.test(route);
  const params: Record<string, string> = {};

  query.forEach((value, key) => {
    if (crud && key === 'page') params['page[offset]'] = String((Math.max(1, Number(value)) - 1) * PER_PAGE);
    else params[`herald_${key}`] = value;
  });

  const id = rest.match(/^\/(\d+)$/)?.[1];
  const data =
    crud && body && (method === 'POST' || method === 'PATCH') ? { data: { type: resource, ...(id ? { id } : {}), attributes: body } } : body;
  const url = `${app.forum.attribute('apiUrl')}/${resource}${crud ? rest : route.startsWith('/mailings') || route.startsWith('/subscribers') ? rest : route}`;
  const qs = new URLSearchParams(params).toString();

  return app.request<any>({ method, url: qs ? `${url}?${qs}` : url, body: data }).then((response) => (crud ? flatten(response) : response));
}

export const PER_PAGE = 50;

function flatten(doc: any): any {
  if (!doc || !('data' in doc)) return doc;

  const one = (r: any) => ({ id: Number(r.id), ...r.attributes });

  return Array.isArray(doc.data)
    ? { data: doc.data.map(one), total: doc.meta?.page?.total ?? doc.data.length, perPage: PER_PAGE, active: doc.meta?.active }
    : { data: one(doc.data) };
}

export function percent(sent: number, total: number): number {
  if (!total) return 100;

  return Math.min(100, Math.floor((sent / total) * 100));
}

export type Block = { id: string; type: string; data: Record<string, any>; style: { padding: number; background: string; hideOnMobile: boolean } };

export type Mailing = {
  id: number;
  subject: string;
  status: 'draft' | 'sending' | 'sent' | 'cancelled' | 'scheduled' | 'skipped';
  type: 'editor' | 'builder';
  preheader: string;
  isTemplate: boolean;
  archivedAt: string | null;
  scheduledAt: string | null;
  timezone: string | null;
  repeat: 'daily' | 'weekly' | 'monthly' | null;
  seriesId: number | null;
  skippedCount: number;
  outcomes?: Record<string, number>;
  blocks?: Block[];
  filters: Record<string, any>;
  recipientTotal: number;
  sentCount: number;
  failedCount: number;
  creator: string | null;
  createdAt: string | null;
  updatedAt: string | null;
  startedAt: string | null;
  completedAt: string | null;
  content?: string;
};

export type Counts = { reach: number; optedOut: number; unconfirmed: number; guests: number; guestPool: number };
