import app from 'flarum/forum/app';
import type { Block } from '../util';
import { t } from '../util';

export type Summary = {
  id: number;
  locale: string;
  enabled: boolean;
  design: boolean;
  texts: number;
  originalChanged: boolean;
  updatedAt: string | null;
};

export type ForumEmail = {
  key: string;
  kind: 'notification' | 'text' | 'view' | 'shared' | 'missing';
  extension: string;
  category: string;
  title: string;
  views: { html: string; text: string } | null;
  texts: Record<string, string>;
  tags: { name: string; description: string }[];
  required: Record<string, string[]>;
  templates: Summary[];
  lastSeenAt: string | null;
};

export type Brand = {
  colors: Record<string, string>;
  font: string;
  width: number;
  tagline: string;
  footer: string;
  social: { network: string; url: string }[];
  logos: Record<string, string>;
};

export type Catalogue = {
  emails: ForumEmail[];
  locales: Record<string, string>;
  defaultLocale: string;
  brandEnabled: boolean;
  brand: Brand;
  blockTypes: string[];
  networks: string[];
};

export type Rendered = { subject: string; html: string; text: string };

export type Template = {
  id: string;
  attributes: {
    emailKey: string;
    locale: string;
    texts: Record<string, string> | null;
    blocks: Block[] | null;
    enabled: boolean;
    originalChanged: boolean;
    revisions: { id: number; createdAt: string; design: boolean; texts: number }[];
  };
};

export const CATEGORIES = ['accounts', 'notifications', 'messages', 'moderation', 'newsletters', 'admin', 'other', 'shared', 'missing'];

export function te(key: string, params: Record<string, any> = {}): any {
  return t(`emails.${key}`, params);
}

export function emails<T = any>(method: string, path: string, body?: any): Promise<T> {
  return app.request<T>({ method, url: `${app.forum.attribute('apiUrl')}/herald-email-templates${path}`, body });
}

let catalogue: Promise<Catalogue> | null = null;

/** One request per visit to these pages; saving forgets it. */
export function loadCatalogue(fresh = false): Promise<Catalogue> {
  if (fresh || !catalogue) catalogue = emails<Catalogue>('GET', '/catalog');

  return catalogue;
}

export function forgetCatalogue() {
  catalogue = null;
}

/** "flarum-mentions" → "Mentions", "fof-follow-tags" → "Follow Tags". */
export function extensionName(id: string): string {
  if (!id || id === 'core') return String(te('core'));

  return id
    .split('-')
    .slice(1)
    .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
    .join(' ');
}

export function isAdmin(): boolean {
  return !!app.session.user?.isAdmin();
}

/** The ICU placeholders a message uses. */
export function placeholders(text: string): string[] {
  return Array.from(new Set(Array.from(String(text).matchAll(/\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*[,}]/g), (m) => m[1])));
}

/** What a text is called on screen, from its translation key. */
export function partName(key: string): string {
  const parts = key.split('.');
  const last = parts.slice(3).join('.') || parts[parts.length - 1];

  if (last === 'subject') return String(te('parts.subject'));
  if (last === 'html.body' || last === 'body') return String(te('parts.body'));
  if (last === 'plain.body') return String(te('parts.plain_body'));

  return last.replace(/[._]/g, ' ').replace(/^\w/, (c) => c.toUpperCase());
}
