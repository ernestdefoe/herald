import app from 'flarum/forum/app';
import Page from 'flarum/common/components/Page';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import Switch from 'flarum/common/components/Switch';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import humanTime from 'flarum/common/helpers/humanTime';
import extractText from 'flarum/common/utils/extractText';
import { CATEGORIES, Catalogue, emails, extensionName, ForumEmail, forgetCatalogue, isAdmin, loadCatalogue, te } from './api';

type Status = 'default' | 'customized' | 'updated' | 'off';

/**
 * Every email the forum sends, grouped by what it is for, with what an admin
 * has changed. One request; filtering happens here.
 */
export default class EmailsPage extends Page {
  data: Catalogue | null = null;
  query = '';
  locale = '';
  status = '';
  switching = false;

  oninit(vnode: any) {
    super.oninit(vnode);

    this.bodyClass = 'App--herald';
    app.setTitle(extractText(te('title')));
    app.history.push('herald.emails', extractText(te('title')));

    if (isAdmin()) this.load();
  }

  load(fresh = false) {
    loadCatalogue(fresh).then((data) => {
      this.data = data;
      m.redraw();
    });
  }

  view() {
    if (!isAdmin()) return <div className="HeraldPage container">{te('admins_only')}</div>;

    return (
      <div className="HeraldPage HeraldEmails container">
        <div className="HeraldPage-header">
          <div>
            <Link className="HeraldEmails-back" href={app.route('herald')}>
              <i className="fas fa-arrow-left" aria-hidden="true" /> {app.translator.trans('ernestdefoe-herald.forum.list.title')}
            </Link>
            <h2>{te('title')}</h2>
            <p className="helpText">{te('intro')}</p>
          </div>
          <div className="HeraldEmails-actions">
            {this.data ? (
              <Switch state={this.data.brandEnabled} loading={this.switching} onchange={(on: boolean) => this.toggleBrand(on)}>
                {te('layout_switch')}
              </Switch>
            ) : null}
            <Button className="Button Button--primary" icon="fas fa-palette" onclick={() => m.route.set(app.route('herald.branding'))}>
              {te('branding_nav')}
            </Button>
          </div>
        </div>

        {this.data ? this.content(this.data) : <LoadingIndicator />}
      </div>
    );
  }

  content(data: Catalogue) {
    const rows = data.emails.filter((email) => this.matches(email));

    return [
      this.filters(data),

      rows.length ? (
        <div className="HeraldEmails-table" role="table">
          <div className="HeraldEmails-row HeraldEmails-row--head" role="row">
            {['email', 'from', 'status', 'languages', 'last_sent'].map((c) => (
              <span role="columnheader">{te(`columns.${c}`)}</span>
            ))}
          </div>
          {CATEGORIES.map((category) => {
            const list = rows.filter((email) => email.category === category);

            return list.length
              ? [
                  <h3 className="HeraldEmails-group">
                    {te(`categories.${category}`)} <span>{list.length}</span>
                  </h3>,
                  list.map((email) => this.row(email, data)),
                ]
              : null;
          })}
        </div>
      ) : (
        <p className="HeraldEmails-empty">{te('empty')}</p>
      ),
    ];
  }

  filters(data: Catalogue) {
    return (
      <div className="HeraldEmails-filters">
        <input
          className="FormControl"
          type="search"
          aria-label={extractText(te('search'))}
          placeholder={extractText(te('search'))}
          value={this.query}
          oninput={(e: any) => (this.query = e.target.value)}
        />
        <select
          className="FormControl"
          aria-label={extractText(te('edit.language'))}
          value={this.locale}
          onchange={(e: any) => (this.locale = e.target.value)}
        >
          <option value="">{te('all_languages')}</option>
          {Object.entries(data.locales).map(([code, name]) => (
            <option value={code}>{name}</option>
          ))}
        </select>
        <select
          className="FormControl"
          aria-label={extractText(te('columns.status'))}
          value={this.status}
          onchange={(e: any) => (this.status = e.target.value)}
        >
          <option value="">{te('all_statuses')}</option>
          {(['default', 'customized', 'updated', 'off'] as Status[]).map((s) => (
            <option value={s}>{te(`status.${s}`)}</option>
          ))}
        </select>
      </div>
    );
  }

  row(email: ForumEmail, data: Catalogue) {
    const status = this.statusOf(email);
    const locales = email.templates.map((tpl) => (tpl.locale ? data.locales[tpl.locale] || tpl.locale : extractText(te('all_languages'))));
    const href = app.route('herald.emails.edit') + '?key=' + encodeURIComponent(email.key) + (this.locale ? '&locale=' + this.locale : '');

    return (
      <Link className={`HeraldEmails-row ${email.kind === 'missing' ? 'HeraldEmails-row--missing' : ''}`} href={href} role="row">
        <span className="HeraldEmails-title" role="cell">
          <span className="HeraldEmails-name">{email.title}</span>
          <span className="HeraldEmails-kind">{te(`kinds.${email.kind}`)}</span>
        </span>
        <span role="cell">{extensionName(email.extension)}</span>
        <span role="cell">
          <span className={`HeraldEmails-status HeraldEmails-status--${status}`}>{te(`status.${status}`)}</span>
        </span>
        <span role="cell" className={locales.length ? '' : 'HeraldEmails-none'}>
          {locales.join(', ') || '—'}
        </span>
        <span role="cell" className={email.lastSeenAt || email.views ? '' : 'HeraldEmails-none'}>
          {email.lastSeenAt ? humanTime(new Date(email.lastSeenAt)) : email.views ? te('never') : '—'}
        </span>
      </Link>
    );
  }

  statusOf(email: ForumEmail): Status {
    const templates = this.locale ? email.templates.filter((tpl) => tpl.locale === this.locale || tpl.locale === '') : email.templates;

    if (!templates.length) return 'default';
    if (templates.some((tpl) => tpl.originalChanged)) return 'updated';
    if (templates.every((tpl) => !tpl.enabled)) return 'off';

    return 'customized';
  }

  matches(email: ForumEmail): boolean {
    if (this.status && this.statusOf(email) !== this.status) return false;

    const q = this.query.trim().toLowerCase();

    return !q || [email.title, email.key, extensionName(email.extension)].some((s) => s.toLowerCase().includes(q));
  }

  toggleBrand(on: boolean) {
    if (!this.data) return;

    this.switching = true;
    emails('POST', '/brand', { enabled: on, brand: this.data.brand })
      .then((result) => {
        this.data!.brandEnabled = result.enabled;
        forgetCatalogue();
      })
      .finally(() => {
        this.switching = false;
        m.redraw();
      });
  }
}
