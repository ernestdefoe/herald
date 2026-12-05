import app from 'flarum/forum/app';
import Page from 'flarum/common/components/Page';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import Switch from 'flarum/common/components/Switch';
import Dropdown from 'flarum/common/components/Dropdown';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import extractText from 'flarum/common/utils/extractText';
import type { Block } from '../util';
import { create } from '../builder/blocks';
import type { Catalogue, ForumEmail, Rendered, Template } from './api';
import { emails, forgetCatalogue, isAdmin, loadCatalogue, partName, placeholders, te } from './api';

type Tab = 'wording' | 'design' | 'plain';

/**
 * One forum email in one language: its wording, a design that replaces its
 * layout, and the plain-text version, with a live preview of what is not
 * saved yet.
 */
export default class EmailEditPage extends Page {
  data: Catalogue | null = null;
  email: ForumEmail | null = null;
  locale = '';
  template: Template | null = null;

  texts: Record<string, string> = {};
  blocks: Block[] | null = null;
  enabled = true;
  dirty = false;
  saving = false;

  tab: Tab = 'wording';
  rendered: Rendered | null = null;
  width: 'desktop' | 'phone' = 'desktop';
  dark = false;
  timer?: number;
  focused: { key: string; el: HTMLTextAreaElement } | null = null;
  Builder: any = null;

  oninit(vnode: any) {
    super.oninit(vnode);

    this.bodyClass = 'App--herald';
    this.locale = m.route.param('locale') || '';

    if (isAdmin()) this.load();
  }

  onremove(vnode: any) {
    super.onremove(vnode);
    clearTimeout(this.timer);
  }

  load() {
    const key = m.route.param('key');

    loadCatalogue().then((data) => {
      this.data = data;
      this.email = data.emails.find((email) => email.key === key) || null;
      if (!this.email) return m.redraw();

      app.setTitle(this.email.title);
      const summary = this.email.templates.find((tpl) => tpl.locale === this.locale);

      (summary ? emails<{ data: Template }>('GET', `/${summary.id}`).then((r) => r.data) : Promise.resolve(null)).then((template) => {
        this.template = template;
        this.texts = { ...(template?.attributes.texts || {}) };
        this.blocks = template?.attributes.blocks || null;
        this.enabled = template ? template.attributes.enabled : true;
        this.dirty = false;
        this.refresh(0);
      });
    });
  }

  view() {
    if (!isAdmin()) return <div className="HeraldPage container">{te('admins_only')}</div>;
    if (!this.data) return <LoadingIndicator />;

    const email = this.email;

    if (!email) return <div className="HeraldPage container">{te('empty')}</div>;

    return (
      <div className="HeraldPage HeraldEmailEdit container">
        <div className="HeraldPage-header">
          <div>
            <Link className="HeraldEmails-back" href={app.route('herald.emails')}>
              <i className="fas fa-arrow-left" aria-hidden="true" /> {te('edit.back')}
            </Link>
            <h2>{email.title}</h2>
            <p className="helpText">{te(`kinds.${email.kind}`)}</p>
          </div>
          {this.actions()}
        </div>

        {this.template?.attributes.originalChanged ? (
          <div className="Alert Alert--warning HeraldEmailEdit-notice">{te('edit.updated_notice')}</div>
        ) : null}

        {this.controls()}

        {this.tab === 'design' ? this.design(email) : this.withPreview(this.tab === 'wording' ? this.wording(email) : this.plain())}
      </div>
    );
  }

  actions() {
    return (
      <div className="HeraldEmailEdit-actions">
        <select
          className="FormControl"
          aria-label={extractText(te('edit.language'))}
          value={this.locale}
          onchange={(e: any) => this.switchLocale(e.target.value)}
        >
          <option value="">{te('all_languages')}</option>
          {Object.entries(this.data!.locales).map(([code, name]) => (
            <option value={code}>{name}</option>
          ))}
        </select>
        {this.history()}
        <Button className="Button" icon="fas fa-undo" disabled={!this.template} onclick={() => this.reset()}>
          {te('edit.reset')}
        </Button>
        <Button className="Button" icon="fas fa-paper-plane" onclick={() => this.test()}>
          {te('edit.test')}
        </Button>
        <Button className="Button Button--primary" icon="fas fa-check" loading={this.saving} disabled={!this.dirty} onclick={() => this.save()}>
          {te('edit.save')}
        </Button>
      </div>
    );
  }

  /** "Use my version" and the tabs. */
  controls() {
    return (
      <div className="HeraldEmailEdit-controls">
        <div className="HeraldEmailEdit-switch">
          <Switch
            state={this.enabled}
            onchange={(on: boolean) => {
              this.enabled = on;
              this.dirty = true;
            }}
          >
            {te('edit.enabled')}
          </Switch>
          <p className="helpText">{te('edit.enabled_help')}</p>
        </div>

        <div className="HeraldEmailEdit-tabs" role="tablist">
          {(['wording', 'design', 'plain'] as Tab[]).map((tab) => (
            <button
              type="button"
              role="tab"
              aria-selected={this.tab === tab}
              className={`HeraldEmailEdit-tab ${this.tab === tab ? 'active' : ''}`}
              onclick={() => this.setTab(tab)}
            >
              {te(`edit.tab_${tab}`)}
            </button>
          ))}
        </div>
      </div>
    );
  }

  withPreview(left: any) {
    return (
      <div className="HeraldEmailEdit-body">
        <div className="HeraldEmailEdit-form">{left}</div>
        {this.preview()}
      </div>
    );
  }

  wording(email: ForumEmail) {
    // Subject, then the body, then the plain-text body, then anything else.
    const rank = (key: string) => (key.endsWith('.subject') ? 0 : key.endsWith('plain.body') ? 2 : key.endsWith('body') ? 1 : 3);
    const keys = Object.keys(email.texts).sort((a, b) => rank(a) - rank(b));
    if (!keys.length) return <p className="helpText">{te('edit.design_none')}</p>;

    return [<p className="helpText">{te('edit.wording_help')}</p>, keys.map((key) => this.textField(email, key))];
  }

  textField(email: ForumEmail, key: string) {
    const original = email.texts[key];
    const tags = placeholders(original);
    const required = email.required[key] || [];
    const id = 'herald-text-' + key.replace(/[^a-z0-9]/gi, '-');

    return (
      <div className="Form-group HeraldEmailEdit-text">
        <label for={id}>{partName(key)}</label>
        <textarea
          id={id}
          className="FormControl"
          rows={key.endsWith('.subject') ? 2 : 5}
          placeholder={original}
          value={this.texts[key] || ''}
          onfocus={(e: any) => (this.focused = { key, el: e.target })}
          oninput={(e: any) => this.setText(key, e.target.value)}
        />
        {tags.length ? (
          <div className="HeraldEmailEdit-tags" aria-label={extractText(te('edit.tags'))}>
            {tags.map((tag) => (
              <button
                type="button"
                className="HeraldEmailEdit-tag"
                onmousedown={(e: MouseEvent) => e.preventDefault()}
                onclick={() => this.insert(key, `{${tag}}`)}
              >
                {`{${tag}}`}
              </button>
            ))}
          </div>
        ) : null}
        {required.length ? <p className="helpText">{te('edit.required', { tags: required.map((r) => `{${r}}`).join(', ') })}</p> : null}
        <p className="helpText HeraldEmailEdit-original">
          {te('edit.original', { text: original })}{' '}
          {this.texts[key] ? (
            <Button className="Button Button--link" onclick={() => this.setText(key, '')}>
              {te('edit.use_original')}
            </Button>
          ) : null}
        </p>
      </div>
    );
  }

  design(email: ForumEmail) {
    if (!email.views) return <p className="helpText">{te('edit.design_none')}</p>;

    if (!this.blocks) {
      return (
        <div className="HeraldEmailEdit-start">
          <p className="helpText">{te('edit.design_help')}</p>
          <Button className="Button Button--primary" icon="fas fa-pencil-ruler" onclick={() => this.startDesign(email)}>
            {te('edit.design_start')}
          </Button>
        </div>
      );
    }

    return this.builder(email);
  }

  builder(email: ForumEmail) {
    if (!this.Builder) {
      import('../builder/Builder').then((module) => {
        this.Builder = module.default;
        m.redraw();
      });

      return <LoadingIndicator />;
    }

    const Builder = this.Builder;

    return [
      <p className="helpText">
        {te('edit.design_help')}{' '}
        <Button
          className="Button Button--link"
          onclick={() => {
            this.blocks = null;
            this.dirty = true;
          }}
        >
          {te('edit.design_remove')}
        </Button>
      </p>,
      <Builder
        blocks={this.blocks}
        types={this.data!.blockTypes}
        meta={{ tags: email.tags, networks: this.data!.networks, forumTags: [] }}
        subject={() => this.rendered?.subject || email.title}
        preheader={() => ''}
        preview={(blocks: Block[]) => this.render({ blocks }).then((r) => r.html)}
        onchange={(blocks: Block[]) => {
          this.blocks = blocks;
          this.dirty = true;
        }}
      />,
    ];
  }

  plain() {
    return [<p className="helpText">{te('edit.plain_help')}</p>, <pre className="HeraldEmailEdit-plain">{this.rendered?.text || ''}</pre>];
  }

  preview() {
    const r = this.rendered;

    return (
      <div className="HeraldEmailEdit-preview">
        <div className="HeraldEmailEdit-previewBar">
          <strong>{te('edit.preview')}</strong>
          {(['desktop', 'phone'] as const).map((w) => (
            <Button
              className={`Button Button--flat ${this.width === w ? 'active' : ''}`}
              aria-pressed={this.width === w}
              onclick={() => (this.width = w)}
            >
              {te(`edit.${w}`)}
            </Button>
          ))}
          {[false, true].map((dark) => (
            <Button
              className={`Button Button--flat ${this.dark === dark ? 'active' : ''}`}
              aria-pressed={this.dark === dark}
              onclick={() => (this.dark = dark)}
            >
              {te(dark ? 'edit.dark' : 'edit.light')}
            </Button>
          ))}
        </div>
        <p className="helpText">{te('edit.sample')}</p>
        {r ? (
          [
            <p className="HeraldEmailEdit-subject">{te('edit.subject', { subject: r.subject })}</p>,
            <iframe
              className={`HeraldEmailEdit-frame HeraldEmailEdit-frame--${this.width} ${this.dark ? 'HeraldEmailEdit-frame--dark' : ''}`}
              title={extractText(te('edit.preview'))}
              sandbox=""
              srcdoc={r.html}
            />,
          ]
        ) : (
          <LoadingIndicator />
        )}
      </div>
    );
  }

  // ---- actions ------------------------------------------------------------

  setTab(tab: Tab) {
    this.tab = tab;
    this.refresh(0);
  }

  setText(key: string, value: string) {
    this.texts[key] = value;
    if (!value) delete this.texts[key];
    this.dirty = true;
    this.refresh();
  }

  insert(key: string, tag: string) {
    const el = this.focused?.key === key ? this.focused.el : null;
    const current = this.texts[key] || this.email!.texts[key];
    const at = el ? el.selectionStart : current.length;

    this.setText(key, current.slice(0, at) + tag + current.slice(el ? el.selectionEnd : at));
  }

  startDesign(email: ForumEmail) {
    const hero = create('hero');
    hero.data.title = email.kind === 'notification' ? '{actor_name}' : email.title;
    hero.data.text = email.kind === 'notification' ? '**{discussion_title}**\n\n{post_excerpt}' : '';
    hero.data.label = email.kind === 'notification' ? extractText(te('edit.read_button')) : '';
    hero.data.url = email.kind === 'notification' ? '{post_url}' : '';
    hero.data.align = 'left';

    this.blocks = [hero];
    this.dirty = true;
  }

  render(extra: Record<string, any> = {}): Promise<Rendered> {
    return emails<Rendered>('POST', '/preview', { emailKey: this.email!.key, locale: this.locale, texts: this.texts, blocks: this.blocks, ...extra });
  }

  refresh(delay = 500) {
    clearTimeout(this.timer);
    this.timer = window.setTimeout(() => {
      this.render().then((r) => {
        this.rendered = r;
        m.redraw();
      });
    }, delay);
  }

  body() {
    return {
      data: {
        type: 'herald-email-templates',
        ...(this.template ? { id: this.template.id } : {}),
        attributes: {
          ...(this.template ? {} : { emailKey: this.email!.key, locale: this.locale }),
          texts: Object.keys(this.texts).length ? this.texts : null,
          blocks: this.blocks,
          enabled: this.enabled,
        },
      },
    };
  }

  save() {
    this.saving = true;

    emails<{ data: Template }>(this.template ? 'PATCH' : 'POST', this.template ? `/${this.template.id}` : '', this.body())
      .then((r) => {
        this.template = r.data;
        this.dirty = false;
        forgetCatalogue();
        app.alerts.show({ type: 'success' }, te('edit.saved'));
      })
      .finally(() => {
        this.saving = false;
        m.redraw();
      });
  }

  reset() {
    if (!this.template || !confirm(extractText(te('edit.reset_confirm')))) return;

    emails('DELETE', `/${this.template.id}`).then(() => {
      forgetCatalogue();
      app.alerts.show({ type: 'success' }, te('edit.reset_done'));
      this.load();
    });
  }

  test() {
    emails<{ to: string }>('POST', '/test', { emailKey: this.email!.key, locale: this.locale, texts: this.texts, blocks: this.blocks }).then((r) =>
      app.alerts.show({ type: 'success' }, te('edit.test_sent', { email: r.to }))
    );
  }

  history() {
    const revisions = this.template?.attributes.revisions || [];

    return (
      <Dropdown
        className="HeraldEmailEdit-history"
        buttonClassName="Button"
        icon="fas fa-history"
        label={te('edit.history')}
        accessibleToggleLabel={extractText(te('edit.history'))}
      >
        {revisions.length ? (
          revisions.map((revision) => (
            <Button icon="fas fa-history" onclick={() => this.restore(revision.id)}>
              {te('edit.history_item', {
                date: new Date(revision.createdAt).toLocaleString(),
                what: [
                  revision.design ? extractText(te('edit.history_design')) : '',
                  revision.texts ? extractText(te('edit.history_texts', { count: revision.texts })) : '',
                ]
                  .filter(Boolean)
                  .join(' + '),
              })}
            </Button>
          ))
        ) : (
          <span className="HeraldEmailEdit-historyEmpty">{te('edit.history_empty')}</span>
        )}
      </Dropdown>
    );
  }

  restore(revision: number) {
    emails<{ data: Template }>('POST', `/${this.template!.id}/restore`, { revision }).then(() => {
      forgetCatalogue();
      app.alerts.show({ type: 'success' }, te('edit.restored'));
      this.load();
    });
  }

  switchLocale(locale: string) {
    if (this.dirty && !confirm(extractText(te('edit.unsaved')))) return;

    m.route.set(app.route('herald.emails.edit') + '?key=' + encodeURIComponent(this.email!.key) + (locale ? '&locale=' + locale : ''));
  }
}
