<?php

namespace ErnestDefoe\Herald\Tests\integration;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\User\User;

/**
 * Users: 1 admin, 2 member, 3 moderator (confirmed, subscribed), 4 opted out,
 * 5 unconfirmed. Mail goes to the log driver, so nothing leaves the machine.
 */
trait SeedsHerald
{
    protected function seedHerald(): void
    {
        $this->setting('mail_driver', 'log');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'optedout', 'email' => 'optedout@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'unconfirmed', 'email' => 'unconfirmed@machine.local', 'is_email_confirmed' => 0],
            ],
            'herald_optouts' => [
                ['user_id' => 4],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
                ['user_id' => 4, 'group_id' => Group::MEMBER_ID],
            ],
            'herald_mailings' => [
                ['id' => 1, 'subject' => 'Hello {member_name}', 'content' => '<t><p>News for the forum</p></t>', 'status' => 'draft', 'created_by' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()],
            ],
        ]);
    }

    /**
     * A request that gets past CSRF for a guest, and authenticates anyone else.
     *
     * The older tests were written against Herald 2.0's plain-JSON routes
     * (/api/herald/mailings…). They are translated here to the JSON:API
     * resources that replaced them (herald-mailings, herald-subscribers), and
     * a resource answer is flattened back to {id, …attributes}, so each test
     * still runs against the real endpoints. JsonApiShapeTest checks the
     * documents themselves.
     */
    protected function call(string $method, string $path, ?int $actor = null, ?array $json = null)
    {
        // The test request does not parse a query string itself.
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $path = (string) parse_url($path, PHP_URL_PATH);

        [$path, $query, $json, $resource] = $this->translate($method, $path, $query, $json);

        $options = $json === null ? [] : ['json' => $json];
        $response = $this->dispatch($method, $path, $query, $options, $actor);

        return $resource ? $this->flatten($response) : $this->withoutVersion($response);
    }

    private const ATTRIBUTES = ['subject', 'content', 'type', 'blocks', 'preheader', 'filters', 'archived'];

    /** @return array{0: string, 1: array, 2: ?array, 3: bool} */
    private function translate(string $method, string $path, array $query, ?array $json): array
    {
        if (! str_starts_with($path, '/api/herald/')) {
            return [$path, $query, $json, false];
        }

        $rest = substr($path, strlen('/api/herald/'));
        $path = match (true) {
            $rest === 'subscribe' => '/api/herald-subscribers/subscribe',
            str_starts_with($rest, 'subscribers') => '/api/herald-subscribers'.substr($rest, strlen('subscribers')),
            str_starts_with($rest, 'mailings') => '/api/herald-mailings'.substr($rest, strlen('mailings')),
            default => '/api/herald-mailings/'.$rest,
        };

        $crud = (bool) preg_match('#^/api/herald-(mailings|subscribers)(/\d+)?$#', $path, $m);

        if (str_ends_with($path, '/deliveries')) {
            $query = array_filter(['herald_page' => $query['page'] ?? null, 'herald_status' => $query['status'] ?? null], fn ($v) => $v !== null);
        }

        if ($crud && $method === 'GET' && empty($m[2])) {
            $page = max(1, (int) ($query['page'] ?? 1));
            $filter = array_filter(['herald_view' => $query['view'] ?? null, 'herald_series' => $query['series'] ?? null, 'herald_q' => $query['q'] ?? null], fn ($v) => $v !== null);
            $query = ['page' => ['offset' => ($page - 1) * 50]] + $filter;
        }

        if ($crud && in_array($method, ['POST', 'PATCH'], true) && $json !== null) {
            $json = ['data' => array_filter([
                'type' => 'herald-'.$m[1],
                'id' => isset($m[2]) ? ltrim($m[2], '/') : null,
                'attributes' => array_intersect_key($json, array_flip(self::ATTRIBUTES)),
            ], fn ($v) => $v !== null)];
        }

        return [$path, $query, $json, $crud];
    }

    private function dispatch(string $method, string $path, array $query, array $options, ?int $actor)
    {

        if ($actor) {
            return $this->send($this->request($method, $path, $options + ['authenticatedAs' => $actor])->withQueryParams($query));
        }

        $request = $this->request($method, $path, $options)->withQueryParams($query);

        return $this->send($method === 'GET' ? $request : $this->requestWithCsrfToken($request));
    }

    /** A custom endpoint's plain JSON, without the `jsonapi` version every answer carries. */
    private function withoutVersion($response)
    {
        $body = json_decode((string) $response->getBody(), true);

        if (! is_array($body) || ! isset($body['jsonapi'])) {
            return $response;
        }

        unset($body['jsonapi']);

        return $response->withBody((new \Laminas\Diactoros\StreamFactory())->createStream((string) json_encode($body)));
    }

    /** A JSON:API answer as Herald 2.0's plain shape: {data: {id, …}} or {data: [...], total, perPage}. */
    private function flatten($response)
    {
        $doc = json_decode((string) $response->getBody(), true);

        if (! is_array($doc) || ! array_key_exists('data', $doc)) {
            return $response;
        }

        unset($doc['jsonapi']);

        $flat = fn (array $resource) => ['id' => (int) $resource['id']] + ($resource['attributes'] ?? []);
        $body = array_is_list($doc['data'])
            ? ['data' => array_map($flat, $doc['data']), 'total' => $doc['meta']['page']['total'] ?? null, 'perPage' => 50] + (isset($doc['meta']['active']) ? ['active' => $doc['meta']['active']] : [])
            : ['data' => $flat($doc['data'])];

        return $response->withBody((new \Laminas\Diactoros\StreamFactory())->createStream((string) json_encode($body)));
    }

    protected function body($response): array
    {
        return json_decode((string) $response->getBody(), true) ?? [];
    }
}
