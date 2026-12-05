<?php

namespace ErnestDefoe\Herald\Api;

use ErnestDefoe\Herald\Settings;
use ErnestDefoe\Herald\Subscriber;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Tobyz\JsonApiServer\Context as BaseContext;

/**
 * `herald-subscribers`: guests who signed up for the newsletter.
 *
 * Staff list them (search by the start of the address), export them as CSV
 * and delete one (the GDPR erasure: their delivery rows go with them). The
 * signup form itself is the one public endpoint here, for guests only.
 *
 * @extends AbstractDatabaseResource<Subscriber>
 */
class SubscriberResource extends AbstractDatabaseResource
{
    public function __construct(
        private Subscribe $subscribe,
        private ExportSubscribers $export,
    ) {
    }

    public function type(): string
    {
        return 'herald-subscribers';
    }

    public function model(): string
    {
        return Subscriber::class;
    }

    public function endpoints(): array
    {
        return [
            // The widget's form. Guest-only and rate-limited inside Subscribe.
            Endpoint\Endpoint::make('herald.subscribers.subscribe')
                ->route('POST', '/subscribe')
                ->action(fn (Context $context) => $this->subscribe->respond($context->request))
                ->response(fn (Context $context, mixed $response) => $response),
            Endpoint\Endpoint::make('herald.subscribers.export')
                ->route('GET', '/export')
                ->authenticated()
                ->can(Settings::PERMISSION)
                ->action(fn () => $this->export->respond())
                ->response(fn (Context $context, mixed $response) => $response),
            Endpoint\Index::make()
                ->authenticated()
                ->can(Settings::PERMISSION)
                ->paginate(MailingResource::PER_PAGE, MailingResource::PER_PAGE)
                ->meta([
                    Schema\Integer::make('active')->get(fn () => Subscriber::query()->active()->count()),
                ]),
            Endpoint\Delete::make()->authenticated()->can(Settings::PERMISSION),
        ];
    }

    /** Newest first; `?herald_q=` matches the start of the address (an indexed lookup). */
    public function scope(Builder $query, BaseContext $context): void
    {
        if (! $context instanceof Context || ! $context->listing()) {
            return;
        }

        $search = mb_strtolower(trim((string) Arr::get($context->request->getQueryParams(), 'herald_q', '')));

        $query->when($search !== '', fn ($q) => $q->where('email', 'like', addcslashes($search, '%_\\').'%'))->orderByDesc('id');
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('email'),
            Schema\Str::make('status')->get(fn (Subscriber $subscriber) => $subscriber->status()),
            Schema\DateTime::make('createdAt')->nullable(),
            Schema\DateTime::make('confirmedAt')->nullable(),
        ];
    }
}
