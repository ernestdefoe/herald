import app from 'flarum/forum/app';
import Page from 'flarum/common/components/Page';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import Switch from 'flarum/common/components/Switch';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import extractText from 'flarum/common/utils/extractText';
import { t } from '../util';
import type { Brand, Catalogue, Rendered } from './api';
import { emails, forgetCatalogue, isAdmin, loadCatalogue, te } from './api';

const NETWORKS = [
  'website',
  'facebook',
  'x',
  'instagram',
  'youtube',
  'tiktok',
  'discord',
  'mastodon',
  'bluesky',
  'threads',
  'linkedin',
  'github',
  'twitch',
  'reddit',
];
const FONTS = ['system', 'serif', 'rounded', 'vazirmatn'];

/**
 * The frame every email shares. The preview shows an account email with the
 * branding as it is on screen, saved or not.
 */
export default class BrandingPage extends Page {
  data: Catalogue | null = null;
  brand: Brand | null = null;
  enabled = false;
  dirty = false;
  saving = false;
  uploading = false;
  logoLocale = '';
  rendered: Rendered | null = null;
  timer?: number;

  oninit(vnode: any) {
    super.oninit(vnode);

    this.bodyClass = 'App--herald';
    app.setTitle(extractText(te('branding.title')));

    if (isAdmin()) {
      loadCatalogue().then((data) => {
        this.data = data;
        this.brand = JSON.parse(JSON.stringify(data.brand));
        this.enabled = data.brandEnabled;
        this.logoLocale = data.defaultLocale;
        this.refresh(0);
      });
    }
  }

  onremove(vnode: any) {
    super.onremove(vnode);
    clearTimeout(this.timer);
  }

  view() {
    if (!isAdmin()) return <div className="HeraldPage container">{te('admins_only')}</div>;
    if (!this.data || !this.brand) return <LoadingIndicator />;

    const brand = this.brand;

    return (
      <div className="HeraldPage HeraldBranding container">
        <div className="HeraldPage-header">
          <div>
            <Link className="HeraldEmails-back" href={app.route('herald.emails')}>
              <i className="fas fa-arrow-left" aria-hidden="true" /> {te('edit.back')}
            </Link>
            <h2>{te('branding.title')}</h2>
            <p className="helpText">{te('branding.intro')}</p>
          </div>
          <Button className="Button Button--primary" icon="fas fa-check" loading={this.saving} disabled={!this.dirty} onclick={() => this.save()}>
            {te('branding.save')}
          </Button>
        </div>

        <div className="HeraldEmailEdit-body">
          <div className="HeraldEmailEdit-form">
            <div className="Form-group">
              <Switch state={this.enabled} onchange={(on: boolean) => this.change(() => (this.enabled = on))}>
                {te('layout_switch')}
              </Switch>
              <p className="helpText">{te('layout_help')}</p>
            </div>

            <fieldset className="HeraldBranding-section">
              <legend>{te('branding.logo')}</legend>
              <p className="helpText">{te('branding.logo_core')}</p>
              <label for="herald-logo-locale">{te('branding.logo_locale')}</label>
              <div className="HeraldBranding-logo">
                <select
                  id="herald-logo-locale"
                  className="FormControl"
                  value={this.logoLocale}
                  onchange={(e: any) => (this.logoLocale = e.target.value)}
                >
                  {Object.entries(this.data.locales).map(([code, name]) => (
                    <option value={code}>{name}</option>
                  ))}
                </select>
                {brand.logos[this.logoLocale] ? <img src={brand.logos[this.logoLocale]} alt="" /> : null}
                <label className="Button">
                  <i className={`icon ${this.uploading ? 'fas fa-spinner fa-spin' : 'fas fa-upload'} Button-icon`} aria-hidden="true" />
                  <span className="Button-label">{t('builder.upload')}</span>
                  <input type="file" accept="image/png,image/jpeg,image/gif" hidden onchange={(e: any) => this.upload(e.target)} />
                </label>
                {brand.logos[this.logoLocale] ? (
                  <Button className="Button Button--link" onclick={() => this.change(() => delete brand.logos[this.logoLocale])}>
                    {t('builder.remove_item')}
                  </Button>
                ) : null}
              </div>
            </fieldset>

            <fieldset className="HeraldBranding-section">
              <legend>{te('branding.colors')}</legend>
              <div className="HeraldBranding-colors">
                {Object.keys(brand.colors).map((name) => (
                  <label className="HeraldBranding-color">
                    <input type="color" value={brand.colors[name]} oninput={(e: any) => this.change(() => (brand.colors[name] = e.target.value))} />
                    <span>
                      {te(`branding.color.${name}`)}
                      <code>{brand.colors[name]}</code>
                    </span>
                  </label>
                ))}
              </div>
              <div className="HeraldBranding-row">
                <div className="Form-group">
                  <label for="herald-font">{te('branding.font')}</label>
                  <select
                    id="herald-font"
                    className="FormControl"
                    value={brand.font}
                    onchange={(e: any) => this.change(() => (brand.font = e.target.value))}
                  >
                    {FONTS.map((font) => (
                      <option value={font}>{te(`branding.fonts.${font}`)}</option>
                    ))}
                  </select>
                </div>
                <div className="Form-group">
                  <label for="herald-width">
                    {te('branding.width')} <code>{brand.width}px</code>
                  </label>
                  <input
                    id="herald-width"
                    type="range"
                    min="480"
                    max="720"
                    step="20"
                    value={brand.width}
                    oninput={(e: any) => this.change(() => (brand.width = Number(e.target.value)))}
                  />
                </div>
              </div>
            </fieldset>

            <fieldset className="HeraldBranding-section">
              <legend>{te('branding.footer')}</legend>
              <div className="Form-group">
                <label for="herald-tagline">{te('branding.tagline')}</label>
                <input
                  id="herald-tagline"
                  className="FormControl"
                  maxlength={120}
                  value={brand.tagline}
                  oninput={(e: any) => this.change(() => (brand.tagline = e.target.value))}
                />
              </div>
              <div className="Form-group">
                <label for="herald-footer">{te('branding.footer')}</label>
                <textarea
                  id="herald-footer"
                  className="FormControl"
                  rows={3}
                  maxlength={1000}
                  value={brand.footer}
                  oninput={(e: any) => this.change(() => (brand.footer = e.target.value))}
                />
                <p className="helpText">{te('branding.footer_help')}</p>
              </div>
              <label>{te('branding.social')}</label>
              {brand.social.map((item, i) => (
                <div className="HeraldBranding-social">
                  <select
                    className="FormControl"
                    aria-label={extractText(t('builder.fields.items'))}
                    value={item.network}
                    onchange={(e: any) => this.change(() => (item.network = e.target.value))}
                  >
                    {NETWORKS.map((n) => (
                      <option value={n}>{t(`builder.networks.${n}`)}</option>
                    ))}
                  </select>
                  <input
                    className="FormControl"
                    aria-label={extractText(t('builder.fields.link'))}
                    placeholder="https://"
                    value={item.url}
                    oninput={(e: any) => this.change(() => (item.url = e.target.value))}
                  />
                  <Button
                    className="Button Button--icon"
                    icon="fas fa-times"
                    aria-label={extractText(t('builder.remove_item'))}
                    onclick={() => this.change(() => brand.social.splice(i, 1))}
                  />
                </div>
              ))}
              <Button
                className="Button"
                icon="fas fa-plus"
                disabled={brand.social.length >= 14}
                onclick={() => this.change(() => brand.social.push({ network: 'website', url: '' }))}
              >
                {t('builder.add_item')}
              </Button>
            </fieldset>
          </div>

          <div className="HeraldEmailEdit-preview">
            <div className="HeraldEmailEdit-previewBar">
              <strong>{te('branding.preview')}</strong>
            </div>
            {this.rendered ? (
              <iframe
                className="HeraldEmailEdit-frame HeraldEmailEdit-frame--desktop"
                title={extractText(te('branding.preview'))}
                sandbox=""
                srcdoc={this.rendered.html}
              />
            ) : (
              <LoadingIndicator />
            )}
          </div>
        </div>
      </div>
    );
  }

  change(apply: () => void) {
    apply();
    this.dirty = true;
    this.refresh();
  }

  refresh(delay = 400) {
    clearTimeout(this.timer);
    this.timer = window.setTimeout(() => {
      emails<Rendered>('POST', '/preview', { emailKey: 'text:core.email.activate_account', brandEnabled: this.enabled, brand: this.brand }).then(
        (r) => {
          this.rendered = r;
          m.redraw();
        }
      );
    }, delay);
  }

  upload(input: HTMLInputElement) {
    const file = input.files?.[0];
    if (!file || !this.brand) return;

    const body = new FormData();
    body.append('image', file);
    this.uploading = true;

    app
      .request<{ url: string }>({ method: 'POST', url: app.forum.attribute('apiUrl') + '/herald/images', serialize: (raw: any) => raw, body })
      .then((r) => this.change(() => (this.brand!.logos[this.logoLocale] = r.url)))
      .finally(() => {
        this.uploading = false;
        input.value = '';
        m.redraw();
      });
  }

  save() {
    this.saving = true;

    emails<{ enabled: boolean; brand: Brand }>('POST', '/brand', { enabled: this.enabled, brand: this.brand })
      .then((r) => {
        this.brand = r.brand;
        this.enabled = r.enabled;
        this.dirty = false;
        forgetCatalogue();
        app.alerts.show({ type: 'success' }, te('branding.saved'));
      })
      .finally(() => {
        this.saving = false;
        m.redraw();
      });
  }
}
