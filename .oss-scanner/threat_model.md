# Threat model: Herald (ernestdefoe/herald)

## What this project does
Herald is bulk email and newsletters for Flarum 2. Staff with the "Send bulk email with Herald" permission (ernestdefoe-herald.send, in the Moderate section; admins always have it) write a mailing in the forum's own editor or in a block builder, pick recipients with filters (groups, joined date, last visit, post counts, suspended; src/Filter), preview it, send a test, and send it now or on a schedule. Sending runs in batches with a record per recipient in herald_deliveries (src/Sending/Processor.php), driven by the queue job ProcessMailing, the every-minute `herald:process` command, or the sender's browser calling the process endpoint. Every member gets their own copy with quick tags filled in (src/Personaliser.php, src/Tag). Guests can subscribe from a widget with double opt-in (herald_subscribers). Members are opted in by default and can opt out from settings or a signed unsubscribe link. Admins can also restyle and reword every email the forum sends (src/Emails, EmailTemplateResource).

It is a tool for reaching every member's inbox, so who can send, what goes in the HTML, and who receives it matter most.

## Where untrusted input enters
- The JSON:API resource herald-mailings (src/Api/MailingResource.php): index, show, create, update, delete, and the actions meta, count, preview, images, copy, test, send, process, cancel, schedule, unschedule, resend-failed and deliveries. All require ernestdefoe-herald.send. Mailing content, blocks, subject, preheader, filters and the preview's userId come from the sender.
- herald-subscribers (src/Api/SubscriberResource.php): the guest signup POST /api/herald-subscribers/subscribe (no auth; guests only; honeypot field; 5 per IP per hour; 3 per address per day; always answers ok), plus index, export (CSV) and delete for senders.
- herald-email-templates (src/Api/EmailTemplateResource.php): catalog, preview, test, brand, restore and CRUD. Admin only.
- Forum routes from extend.php: GET/POST /herald/unsubscribe/{user}/{token}, GET/POST /herald/unsubscribe/s/{subscriber}/{token}, GET/POST /herald/confirm/{subscriber}/{token}. The POST routes are CSRF-exempt because the token is the proof and mail clients send one-click unsubscribes with no session.
- The user field heraldSubscribed on UserResource: visible and writable only by the user themself.
- Member-controlled text that lands in emails: display name, username and counts (MemberTags), and discussion titles, authors and excerpts in a "Latest discussions" block (src/Builder/Discussions.php).
- Images uploaded by senders (src/Api/UploadImage.php): 8 MB, 40 megapixels, JPEG/PNG/GIF/WebP only, re-encoded, saved under assets/herald with a random name.

## Trust boundaries
- Guest → member → sender (any group granted ernestdefoe-herald.send) → administrator. A sender is trusted to email the membership, not to be an admin. Senders see guest subscribers' emails (that list is theirs to manage) and members' usernames in delivery records, but must not get members' email addresses, other private member data, or the admin-only email templates.
- Mailing HTML: editor mailings are parsed by Flarum's formatter with the sender as actor (Mailing::setSource) and rendered raw into views/email/html.blade.php (`{!! $body !!}`). Builder "html" blocks go through src/Builder/Html.php, an allow-list cleaner (DOMDocument; drops script, style, iframe, form, svg and more; keeps a fixed tag and attribute list; links must be http, https, mailto, a site path or a URL quick tag; images must be https or Herald's own assets; style values with url(), expression, @import and similar are dropped). Previews show in sandboxed iframes without allow-scripts.
- Member values put into an email are HTML-escaped by Personaliser::html and URL-encoded inside addresses. A member who can get markup into everyone's mailing through their name or a discussion title crosses a boundary.
- Discussion lists in mailings are built as a Guest sees the forum (whereVisibleTo(new Guest), not private, not hidden) and frozen when the send starts. Anything a guest cannot see must not reach recipients.
- Recipients: members with a confirmed email who have not opted out (OptOut), matched by the filters; plus active guest subscribers whose address is not a member's. A suspended or opted-out member, or an unconfirmed subscriber, must not be mailed.
- Tokens: unsubscribe tokens are HMAC-SHA256 of id and lowercased email with the secret ernestdefoe-herald.secret, cut to 40 hex characters, compared with hash_equals, with no expiry (src/Unsubscribe/Token.php). Signup confirm tokens are 24 random bytes, stored as SHA-256, valid 48 hours, single use (src/Subscriber.php). Preview as another member replaces their unsubscribe link with "#unsubscribe".

## Components that matter most / least
- Most: the permission checks on every endpoint in MailingResource, SubscriberResource and EmailTemplateResource; src/Builder/Html.php and src/Builder/Url.php; src/Personaliser.php; src/Builder/Discussions.php; src/Audience.php and src/Filter; src/Unsubscribe/Token.php, src/Http/UnsubscribeController.php, src/Http/ConfirmController.php; src/Api/Subscribe.php and src/Signup.php; src/Api/PreviewMailing.php (preview as any userId); src/Api/ListDeliveries.php and ExportSubscribers.php.
- Less: scheduling (src/Sending/Schedule*), batch sizes and limits (src/Sending/Limits.php), branding colours, plain-text conversion, starter templates, the admin settings page.
- Out of scope: the mail transport and receiving mail clients, Flarum core's formatter and mailer, other extensions that add tags or filters through src/Extend/Herald.php (they are installed code).

## How to exercise it
- `ext-test` runs the unit suite (tests/unit: EmailHtml, Personaliser, PlainText) and the integration suite (tests/integration: mailings, builder, deliveries, discussions block, scheduling, subscribers, unsubscribe, forum emails) offline on SQLite.
- `forum-start` serves a forum with Herald enabled at http://127.0.0.1:8080/ (PHP's built-in server, no proxy). Accounts: admin (administrator), mod (Mods group), alice and bob (members), password "password"; a discussion by alice exists. No network. Mail goes to the log, so confirm and unsubscribe links can be read there.
- Staff pages are at /herald, /herald/new and /herald/emails. Grant the send permission to Mods to test a non-admin sender as mod. Give alice or bob a display name with markup and send a mailing to see how it lands. `php flarum herald:process` pushes a send along if nothing else does.

## How we rate severity
- Critical: a guest or member can send a mailing, or change one that is then sent; code execution; admin takeover; a sender or guest reading members' email addresses at scale.
- High: any herald-mailings or herald-subscribers action other than subscribe reachable without the send permission, or any herald-email-templates endpoint reachable by a non-admin; stored XSS or markup injection by a member (name, title, excerpt) into mail sent to others; HTML that escapes Html::clean (script, event handlers, javascript: links, CSS that loads remote content) in mail, or script running in a preview; private, hidden or tag-restricted content sent to recipients who may not see it; mail sent to opted-out, unconfirmed or filtered-out people; forging or reusing unsubscribe or confirm tokens to change someone else's subscription; member email addresses disclosed to a sender who is not an admin.
- Medium: issues that need a sender or admin to act on attacker input in a non-obvious way; guest signup used to mail third parties beyond its limits, or to tell members' addresses apart from others; CSRF on low-impact actions; preview-as-member showing data that member hides.
- Low: denial of service that needs a sender or admin (huge mailings, large images, repeated resends), hardening without a demonstrated exploit.
- Administrators are fully trusted. An admin rewording the password reset email, or a sender writing a rude newsletter, is not a vulnerability.

## Anything to leave alone
- Members are opted in by default, as the README says.
- Unsubscribe links never expire and work without signing in. GET only shows a page; POST acts.
- The unsubscribe and confirm POST routes are CSRF-exempt on purpose.
- Senders can edit, send and delete any mailing, not only their own.
