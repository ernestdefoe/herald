import Extend from 'flarum/common/extenders';

export default [
  /*
   * Staff-only pages, so they are lazy chunks: members and guests never
   * download the composer, the mailing list or their modals.
   *
   * 🚨 The fixed paths come before `/herald/:id`, which would otherwise match
   * "emails" and "branding" as a mailing id.
   */
  new Extend.Routes()
    .add('herald', '/herald', () => import('./components/HeraldListPage'))
    .add('herald.new', '/herald/new', () => import('./components/HeraldEditPage'))
    // Every email the forum sends: admins only.
    .add('herald.emails', '/herald/emails', () => import('./emails/EmailsPage'))
    .add('herald.emails.edit', '/herald/emails/edit', () => import('./emails/EmailEditPage'))
    .add('herald.branding', '/herald/branding', () => import('./emails/BrandingPage'))
    .add('herald.edit', '/herald/:id', () => import('./components/HeraldEditPage')),
];
