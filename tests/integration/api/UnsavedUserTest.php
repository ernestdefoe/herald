<?php

namespace ErnestDefoe\Herald\Tests\integration\api;

use Flarum\Extend;
use Flarum\Testing\integration\TestCase;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * An account still being created never makes Herald throw, and can't set its own opt-out
 * before it exists.
 *
 * fof/anti-spam asks can() about a member while they sign up, before they have an id (Kiosk
 * 1.7.1 and Gatehouse 1.5.3 broke there).
 */
class UnsavedUserTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-approval', 'flarum-flags', 'fof-anti-spam', 'ernestdefoe-herald');
        // A browser carries a CSRF token; a test request as a guest has none.
        $this->extend((new Extend\Csrf())->exemptRoute('users.create'));
        $this->setting('fof-anti-spam.content-filter.blocked_words', 'spammer');
        $this->setting('fof-anti-spam.content-filter.spam_threshold', 1);
        $this->setting('fof-anti-spam.registrationThrottleSeconds', 0);
    }

    #[Test]
    public function sign_ups_are_checked_by_anti_spam_and_start_subscribed(): void
    {
        $this->app();

        $new = new User();
        $new->is_email_confirmed = true;
        $this->assertFalse($new->can('discussion.hide'));

        $this->assertSame(422, $this->register('spammer', 'spam@machine.local')->getStatusCode());

        $response = $this->register('newcomer', 'fine@machine.local');
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertArrayNotHasKey('heraldSubscribed', json_decode((string) $response->getBody(), true)['data']['attributes']);
        $this->assertSame(0, $this->database()->table('herald_optouts')->count());

        // Only the member themself sets it, once the account exists.
        $response = $this->register('optout', 'out@machine.local', ['heraldSubscribed' => false]);
        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
    }

    /** Sign up through a provider: its email confirms the account before it is saved. */
    private function register(string $username, string $email, array $extra = []): ResponseInterface
    {
        $token = RegistrationToken::generate('test', $username, ['email' => $email], []);
        $token->save();

        return $this->send($this->request('POST', '/api/users', [
            'json' => ['data' => ['type' => 'users', 'attributes' => ['username' => $username, 'token' => $token->token] + $extra]],
        ]));
    }
}
