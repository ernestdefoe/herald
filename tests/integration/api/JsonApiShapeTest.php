<?php

namespace ErnestDefoe\Herald\Tests\integration\api;

use ErnestDefoe\Herald\Tests\integration\SeedsHerald;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The documents themselves, without SeedsHerald's translation: mailings and
 * subscribers are JSON:API resources.
 */
class JsonApiShapeTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use SeedsHerald;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-herald');
        $this->seedHerald();
    }

    #[Test]
    public function mailings_are_a_jsonapi_resource(): void
    {
        $response = $this->send($this->request('POST', '/api/herald-mailings', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'herald-mailings', 'attributes' => ['subject' => 'Hello', 'content' => 'News']]],
        ]));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $created = $this->body($response)['data'];
        $this->assertSame('herald-mailings', $created['type']);
        $this->assertSame('Hello', $created['attributes']['subject']);
        $this->assertSame('editor', $created['attributes']['type']);
        $this->assertSame('draft', $created['attributes']['status']);

        $list = $this->body($this->send($this->request('GET', '/api/herald-mailings', ['authenticatedAs' => 1])));
        $this->assertSame(2, $list['meta']['page']['total']);
        $this->assertArrayHasKey('outcomes', $list['data'][0]['attributes']);
        $this->assertArrayNotHasKey('content', $list['data'][0]['attributes'], 'the list leaves the body out');

        $show = $this->body($this->send($this->request('GET', '/api/herald-mailings/'.$created['id'], ['authenticatedAs' => 1])))['data'];
        $this->assertSame('News', $show['attributes']['content']);

        $this->assertSame(403, $this->send($this->request('GET', '/api/herald-mailings', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertContains($this->send($this->request('GET', '/api/herald-mailings'))->getStatusCode(), [401, 403]);
    }

    #[Test]
    public function subscribers_are_a_jsonapi_resource(): void
    {
        $this->database()->table('herald_subscribers')->insert(['email' => 'reader@example.com', 'created_at' => \Carbon\Carbon::now(), 'confirmed_at' => \Carbon\Carbon::now()]);

        $list = $this->body($this->send($this->request('GET', '/api/herald-subscribers', ['authenticatedAs' => 1])->withQueryParams(['herald_q' => 'read'])));
        $this->assertSame('herald-subscribers', $list['data'][0]['type']);
        $this->assertSame('confirmed', $list['data'][0]['attributes']['status']);
        $this->assertSame(1, $list['meta']['active']);

        $none = $this->body($this->send($this->request('GET', '/api/herald-subscribers', ['authenticatedAs' => 1])->withQueryParams(['herald_q' => 'example'])));
        $this->assertSame([], $none['data'], 'the search matches the start of the address');
    }

    #[Test]
    public function an_ordinary_page_does_not_look_up_the_members_opt_out(): void
    {
        $queries = [];
        $this->app()->getContainer()->make(\Illuminate\Database\ConnectionInterface::class)->listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->assertSame(200, $this->send($this->request('GET', '/api', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertSame(200, $this->send($this->request('GET', '/api/discussions', ['authenticatedAs' => 2]))->getStatusCode());
        // (The wording loader runs only when translations are rebuilt, as on this cold test forum.)
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'herald_optouts'))));

        $own = json_decode((string) $this->send($this->request('GET', '/api/users/2', ['authenticatedAs' => 2]))->getBody(), true);
        $this->assertTrue($own['data']['attributes']['heraldSubscribed'], 'the Settings page still gets it');
    }
}
