<?php

namespace ErnestDefoe\Herald\Tests\integration\emails;

use Carbon\Carbon;
use ErnestDefoe\Herald\Emails\Overrides;
use ErnestDefoe\Herald\Mail\Renderer;
use ErnestDefoe\Herald\Mailing;
use ErnestDefoe\Herald\Tests\fixtures\PingBlueprint;
use ErnestDefoe\Herald\Tests\integration\SeedsHerald;
use Flarum\Extend;
use Flarum\Locale\LocaleManager;
use Flarum\Notification\NotificationMailer;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\AccountActivationMailer;
use Flarum\User\Event\Registered;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

/**
 * Forum emails end to end: every assertion is on the message the mail
 * TRANSPORT received, finished and restored, never on an event (core's
 * MutateEmail halts the MessageSending dispatch, so a later listener never
 * runs) and never on a rendered view alone.
 */
class ForumEmailsTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use SeedsHerald;

    private const KEY = 'notification:heraldPing';

    private object $transport;

    protected function setUp(): void
    {
        parent::setUp();

        // Markdown on, as on a default install: core's notification footer is
        // Markdown, and its links only become links through flarum/markdown.
        $this->extension('flarum-markdown', 'ernestdefoe-herald');
        $this->extend(
            (new Extend\Notification())->type(PingBlueprint::class, ['email']),
            (new Extend\View())->namespace('herald-test', __DIR__.'/../../fixtures/views'),
        );

        $this->seedHerald();
        $this->prepareDatabase([
            User::class => [
                // The actor's name is markup on purpose: it must arrive as text.
                ['id' => 6, 'username' => '<b>Evil</b> & co', 'email' => 'evil@machine.local', 'is_email_confirmed' => 1],
            ],
            'discussions' => [
                ['id' => 1, 'title' => 'Night <i>shots</i>', 'slug' => 'night-shots', 'created_at' => Carbon::now(), 'user_id' => 6, 'first_post_id' => 1, 'comment_count' => 1, 'last_post_number' => 1],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => Carbon::now(), 'user_id' => 6, 'type' => 'comment', 'content' => '<t><p>The f/1.8 lens <b>works</b> &amp; focuses &lt;fast&gt;.</p></t>'],
            ],
        ]);
    }

    /**
     * The fixture's wording. Added once the app is up: in the test harness the
     * locale manager is built before extenders run, so Extend\Locales would
     * never be applied. Herald's wording source is then re-added so it stays
     * last, as it is on a real forum.
     */
    protected function app()
    {
        $app = parent::app();

        if (empty($this->wordingReady)) {
            $this->wordingReady = true;
            $container = $app->getContainer();
            $container->make(LocaleManager::class)->addTranslations('en', __DIR__.'/../../fixtures/locale/en.yml');
            $container->make(Overrides::class)->forget(true);
        }

        return $app;
    }

    private bool $wordingReady = false;

    private function capture(): void
    {
        $this->transport = new class extends AbstractTransport {
            /** @var list<Email> */
            public array $sent = [];

            protected function doSend(SentMessage $message): void
            {
                $original = $message->getOriginalMessage();

                if ($original instanceof Email) {
                    $this->sent[] = $original;
                }
            }

            public function __toString(): string
            {
                return 'capture://';
            }
        };

        $this->app()->getContainer()->make('mailer')->setSymfonyTransport($this->transport);
    }

    private function sendPing(): Email
    {
        $this->capture();
        $container = $this->app()->getContainer();
        $post = Post::query()->findOrFail(1);

        $container->make(NotificationMailer::class)->send(new PingBlueprint($post, User::query()->findOrFail(6)), User::query()->findOrFail(2));

        $this->assertCount(1, $this->transport->sent);

        return $this->transport->sent[0];
    }

    private function assertNoMarkers(Email $email): void
    {
        foreach ([$email->getSubject(), $email->getHtmlBody(), $email->getTextBody()] as $part) {
            $this->assertDoesNotMatchRegularExpression('/flarumsafevalue/i', (string) $part);
        }
    }

    private function customise(array $attributes, int $status = 201): array
    {
        $response = $this->call('POST', '/api/herald-email-templates', 1, [
            'data' => ['type' => 'herald-email-templates', 'attributes' => $attributes + ['emailKey' => self::KEY]],
        ]);

        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());

        return $this->body($response);
    }

    #[Test]
    public function an_email_nobody_changed_goes_out_as_its_extension_wrote_it_without_a_herald_query(): void
    {
        // Warm the override map once, as the first send after a save would.
        $this->sendPing();

        $queries = [];
        $this->app()->getContainer()->make(ConnectionInterface::class)->listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $email = $this->sendPing();

        $this->assertStringContainsString('pinged you in', (string) $email->getHtmlBody());
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'herald_'))));
        $this->assertNoMarkers($email);
    }

    #[Test]
    public function new_wording_is_used_and_values_stay_text(): void
    {
        $this->customise(['texts' => [
            'herald-test.email.ping.subject' => 'Heads up: {username} in {title}',
            'herald-test.email.ping.html.body' => 'Look, **{username}** wrote in {title}.',
            'herald-test.email.ping.plain.body' => 'Look, {username} wrote in {title}.',
        ]]);

        $email = $this->sendPing();

        $this->assertSame('Heads up: <b>Evil</b> & co in Night <i>shots</i>', $email->getSubject());
        $this->assertStringContainsString('Look, <strong>&lt;b&gt;Evil&lt;/b&gt; &amp; co</strong> wrote in Night &lt;i&gt;shots&lt;/i&gt;.', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('<b>Evil', (string) $email->getHtmlBody());
        $this->assertStringContainsString('Look, <b>Evil</b> & co wrote in Night <i>shots</i>.', (string) $email->getTextBody());
        $this->assertNoMarkers($email);
    }

    #[Test]
    public function a_design_replaces_the_layout_and_keeps_the_unsubscribe_footer(): void
    {
        $this->customise(['blocks' => [
            ['id' => 'h', 'type' => 'hero', 'data' => ['title' => '{actor_name} pinged you', 'text' => 'In **{discussion_title}**: {post_excerpt}', 'label' => 'Read it', 'url' => '{post_url}']],
        ]]);

        $this->sendPing(); // the first send after a save rebuilds the cached map

        $queries = [];
        $this->app()->getContainer()->make(ConnectionInterface::class)->listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $email = $this->sendPing();
        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();

        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'herald_'))), 'a redesigned email is served from the cache');

        $this->assertStringContainsString('&lt;b&gt;Evil&lt;/b&gt; &amp; co pinged you', $html);
        $this->assertStringContainsString('<strong>Night &lt;i&gt;shots&lt;/i&gt;</strong>', $html);
        $this->assertStringContainsString('The f/1.8 lens works &amp; focuses &lt;fast&gt;.', $html, 'escaped once, not twice');
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertMatchesRegularExpression('#href="http://localhost/d/1[^"]*/1"#', $html);
        $this->assertStringContainsString('/notifications/unsubscribe/', $html);
        $this->assertStringNotContainsString('pinged you in', $html, 'the original body is gone');
        $this->assertStringContainsString('Read it: http://localhost/d/1', $text);
        $this->assertStringContainsString('/notifications/unsubscribe/', $text);
        $this->assertMatchesRegularExpression('/Evil.* co PINGED YOU/', $text, 'the tag is filled, not upper-cased');
        $this->assertDoesNotMatchRegularExpression('/\{[a-z_]+\}/i', $html.$text, 'every tag is filled');
        $this->assertStringNotContainsString('%7B', $html);
        $this->assertNoMarkers($email);
    }

    #[Test]
    public function a_broken_design_sends_the_original_instead(): void
    {
        $this->customise(['blocks' => [['id' => 'h', 'type' => 'text', 'data' => ['text' => 'Hello']]]]);

        // Corrupt what the cache holds, as a bad deploy might.
        $cache = $this->app()->getContainer()->make(Cache::class);
        $map = $this->app()->getContainer()->make(Overrides::class)->map();
        $map['views']['herald-test::emails.html.ping']['']['blocks'] = [['type' => 'text']];
        $cache->forever(Overrides::CACHE_KEY, $map);

        $email = $this->sendPing();

        $this->assertStringContainsString('pinged you in', (string) $email->getHtmlBody());
    }

    #[Test]
    public function branding_frames_every_email_and_rtl_follows_the_language(): void
    {
        $response = $this->call('POST', '/api/herald-email-templates/brand', 1, [
            'enabled' => true,
            'brand' => ['colors' => ['header' => '#123456'], 'tagline' => 'Cameras <and> lenses', 'footer' => 'Made with **care**'],
        ]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $email = $this->sendPing();
        $html = (string) $email->getHtmlBody();

        $this->assertStringContainsString('#123456', $html);
        $this->assertStringContainsString('Cameras &lt;and&gt; lenses', $html);
        $this->assertStringContainsString('<strong>care</strong>', $html);
        $this->assertStringContainsString('dir="ltr"', $html);
        $this->assertStringContainsString('pinged you in', $html);
        $this->assertNoMarkers($email);
    }

    /**
     * mabioca, ernestdefoe.online d/103: Gmail drops <html dir>, so a Persian
     * notification lost its direction while "Send a test to me" (whose body
     * always sits in a dir'd wrapper) looked fine. Every path now says it on
     * the elements inboxes keep.
     */
    #[Test]
    public function a_real_notification_in_a_right_to_left_language_keeps_its_direction_in_gmail(): void
    {
        $this->setting('default_locale', 'fa');
        $response = $this->call('POST', '/api/herald-email-templates/brand', 1, ['enabled' => true, 'brand' => []]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        // The extension's own view inside the branded frame.
        $html = (string) $this->sendPing()->getHtmlBody();
        $this->assertStringContainsString('pinged you in', $html);
        $this->assertMatchesRegularExpression('#<table[^>]*dir="rtl"[^>]*style="[^"]*direction:rtl;text-align:right;#', $html, 'the content table');
        $this->assertSame(4, preg_match_all('#<td dir="rtl"[^>]*style="direction:rtl;text-align:right;#', $html), 'header, body and footer cells');
        $this->assertStringNotContainsString('dir="ltr"', $html);
        $this->assertMatchesRegularExpression('#<a href="http://localhost/notifications/unsubscribe/2/[^"]+"[^>]*>#', $html, 'the unsubscribe link is a link');
        $this->assertStringNotContainsString('](http', $html, 'no Markdown left in the footer');

        // A redesigned body.
        $this->customise(['blocks' => [['id' => 'h', 'type' => 'text', 'data' => ['text' => 'Hello {actor_name}']]]]);
        $this->sendPing();
        $html = (string) $this->sendPing()->getHtmlBody();
        $this->assertMatchesRegularExpression('#class="herald-built" dir="rtl" style="direction:rtl;text-align:right;#', $html);

        // A bulk mailing, rendered in the reader's language.
        $mailing = Mailing::query()->findOrFail(1);
        $html = $this->app()->getContainer()->make(Renderer::class)->template($mailing, 'fa')->html;
        $this->assertMatchesRegularExpression('#class="herald-(built|body)" dir="rtl" style="[^"]*direction: ?rtl; ?text-align: ?right;#', $html);
        $this->assertStringContainsString('dir="ltr"', $this->app()->getContainer()->make(Renderer::class)->template($mailing, 'en')->html);
    }

    #[Test]
    public function account_emails_take_new_wording_and_must_keep_their_link(): void
    {
        $this->customise(['emailKey' => 'text:core.email.activate_account', 'texts' => ['core.email.activate_account.body' => 'Welcome to {forum}! Confirm here: {url}']]);
        $this->customise(['emailKey' => 'text:core.email.confirm_email', 'texts' => ['core.email.confirm_email.body' => 'No link at all']], 422);

        $this->capture();
        $user = User::query()->findOrFail(5);
        $this->app()->getContainer()->make(AccountActivationMailer::class)->handle(new Registered($user, $user));

        $email = $this->transport->sent[0];
        $this->assertStringContainsString('Welcome to', (string) $email->getTextBody());
        $this->assertStringContainsString('/confirm/', (string) $email->getTextBody());
        $this->assertNoMarkers($email);
    }

    #[Test]
    public function broken_or_unknown_placeholders_are_refused(): void
    {
        $this->customise(['texts' => ['herald-test.email.ping.subject' => 'Oops {username']], 422);
        $this->customise(['texts' => ['herald-test.email.ping.subject' => 'Hi {nobody}']], 422);
        $this->customise(['texts' => ['core.email.greeting' => 'Not this email']], 422);
    }

    #[Test]
    public function the_catalogue_finds_core_and_extension_emails_and_is_for_admins_only(): void
    {
        $this->assertSame(403, $this->call('GET', '/api/herald-email-templates/catalog', 3)->getStatusCode());

        $response = $this->call('GET', '/api/herald-email-templates/catalog', 1);
        $this->assertSame(200, $response->getStatusCode());
        $keys = array_column($this->body($response)['emails'], 'key');

        $this->assertContains(self::KEY, $keys);
        $this->assertContains('text:core.email.activate_account', $keys);
        $this->assertContains('text:core.email.reset_password', $keys);
    }

    #[Test]
    public function the_catalogue_costs_the_same_queries_for_one_change_or_many(): void
    {
        $count = function (): int {
            $queries = 0;
            $connection = $this->app()->getContainer()->make(ConnectionInterface::class);
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->assertSame(200, $this->call('GET', '/api/herald-email-templates/catalog', 1)->getStatusCode());
            $queries = count($connection->getQueryLog());
            $connection->disableQueryLog();

            return $queries;
        };

        $this->customise(['texts' => ['herald-test.email.ping.subject' => 'One {username}']]);
        $one = $count();

        foreach (['activate_account', 'confirm_email', 'reset_password'] as $email) {
            $this->customise(['emailKey' => 'text:core.email.'.$email, 'texts' => ['core.email.'.$email.'.subject' => 'Changed']]);
        }
        $this->customise(['locale' => 'en', 'texts' => ['herald-test.email.ping.subject' => 'English {username}']]);

        $this->assertSame($one, $count());
    }

    #[Test]
    public function members_and_moderators_get_nothing(): void
    {
        $id = $this->customise(['texts' => ['herald-test.email.ping.subject' => 'Admin {username}']])['data']['id'];

        foreach ([2, 3] as $actor) {
            foreach ([
                ['GET', '/api/herald-email-templates/catalog', null],
                ['GET', '/api/herald-email-templates/'.$id, null],
                ['POST', '/api/herald-email-templates/preview', ['emailKey' => self::KEY]],
                ['POST', '/api/herald-email-templates/test', ['emailKey' => self::KEY]],
                ['POST', '/api/herald-email-templates/brand', ['enabled' => true]],
                ['POST', '/api/herald-email-templates/'.$id.'/restore', ['revision' => 1]],
                ['PATCH', '/api/herald-email-templates/'.$id, ['data' => ['type' => 'herald-email-templates', 'id' => $id, 'attributes' => ['enabled' => false]]]],
                ['DELETE', '/api/herald-email-templates/'.$id, null],
            ] as [$method, $path, $body]) {
                $this->assertContains($this->call($method, $path, $actor, $body)->getStatusCode(), [401, 403, 404], "$method $path as user $actor");
            }
        }

        $this->assertSame(1, $this->database()->table('herald_email_templates')->count(), 'nothing was changed or deleted');
        $this->assertNull($this->database()->table('settings')->where('key', 'ernestdefoe-herald.brand_enabled')->value('value'));
    }

    #[Test]
    public function preview_and_reset(): void
    {
        $response = $this->call('POST', '/api/herald-email-templates/preview', 1, [
            'emailKey' => self::KEY,
            'texts' => ['herald-test.email.ping.subject' => 'Preview {username}'],
            'blocks' => [['id' => 'a', 'type' => 'text', 'data' => ['text' => 'Hi {member_name}']]],
        ]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $preview = $this->body($response);
        $this->assertStringStartsWith('Preview ', $preview['subject']);
        $this->assertStringContainsString('Hi admin', $preview['html']);
        $this->assertDoesNotMatchRegularExpression('/flarumsafevalue/i', $preview['html'].$preview['text']);

        $id = $this->customise(['texts' => ['herald-test.email.ping.subject' => 'Changed {username}']])['data']['id'];
        $this->assertSame(204, $this->call('DELETE', '/api/herald-email-templates/'.$id, 1)->getStatusCode());
        $this->assertSame('<b>Evil</b> & co pinged you in Night <i>shots</i>', $this->sendPing()->getSubject());
    }
}
