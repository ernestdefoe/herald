<?php

namespace ErnestDefoe\Herald\Api;

use Carbon\Carbon;
use ErnestDefoe\Herald\Builder\Blocks;
use ErnestDefoe\Herald\Mailing;
use ErnestDefoe\Herald\Settings;
use ErnestDefoe\Herald\Starters;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Foundation\ValidationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tobyz\JsonApiServer\Context as BaseContext;

/**
 * `herald-mailings`: the mailings, templates and series issues staff write.
 *
 * Listing, reading, creating, editing and deleting are JSON:API. Sending,
 * scheduling, testing and the rest are actions on a mailing, with no
 * resource shape of their own: custom endpoints here that run the matching
 * Action class and answer the plain JSON Herald's pages read. Every endpoint
 * needs the Herald permission.
 *
 * @extends AbstractDatabaseResource<Mailing>
 */
class MailingResource extends AbstractDatabaseResource
{
    public const PER_PAGE = 50;

    /** Custom endpoints: name => [method, path, action class]. */
    private const ACTIONS = [
        'meta' => ['GET', '/meta', Meta::class],
        'count' => ['POST', '/count', CountRecipients::class],
        'preview' => ['POST', '/preview', PreviewMailing::class],
        'images' => ['POST', '/images', UploadImage::class],
        'copy' => ['POST', '/{id}/copy', CopyMailing::class],
        'test' => ['POST', '/{id}/test', TestMailing::class],
        'send' => ['POST', '/{id}/send', SendMailing::class],
        'process' => ['POST', '/{id}/process', ProcessBatch::class],
        'cancel' => ['POST', '/{id}/cancel', CancelMailing::class],
        'schedule' => ['POST', '/{id}/schedule', ScheduleMailing::class],
        'unschedule' => ['DELETE', '/{id}/schedule', ScheduleMailing::class],
        'resend_failed' => ['POST', '/{id}/resend-failed', ResendFailed::class],
        'deliveries' => ['GET', '/{id}/deliveries', ListDeliveries::class],
    ];

    /** @var array<int, array<string, int>> delivery outcomes of the mailings being listed */
    private array $outcomes = [];

    public function __construct(
        private Container $container,
        private Blocks $blocks,
        private Starters $starters,
        private TranslatorInterface $translator,
    ) {
    }

    public function type(): string
    {
        return 'herald-mailings';
    }

    public function model(): string
    {
        return Mailing::class;
    }

    public function endpoints(): array
    {
        $endpoints = [];

        foreach (self::ACTIONS as $name => [$method, $path, $action]) {
            $endpoints[] = Endpoint\Endpoint::make('herald.mailings.'.$name)
                ->route($method, $path)
                ->authenticated()
                ->can(Settings::PERMISSION)
                ->action(fn (Context $context) => $this->container->make($action)->respond($context->request, $context->getActor()));
        }

        return [
            ...$endpoints,
            Endpoint\Index::make()
                ->authenticated()
                ->can(Settings::PERMISSION)
                ->eagerLoad(['creator'])
                ->paginate(self::PER_PAGE, self::PER_PAGE)
                ->beforeSerialization(fn (Context $context, array $results) => $this->loadOutcomes($results['models'] ?? [])),
            Endpoint\Show::make()->authenticated()->can(Settings::PERMISSION)->eagerLoad(['creator']),
            Endpoint\Create::make()->authenticated()->can(Settings::PERMISSION),
            Endpoint\Update::make()->authenticated()->can(Settings::PERMISSION)->eagerLoad(['creator']),
            Endpoint\Delete::make()->authenticated()->can(Settings::PERMISSION),
        ];
    }

    /**
     * The list page's views: mailings (default), templates, archived
     * templates, or one series' issues. Issues and templates stay out of the
     * mailings list. Newest first.
     */
    public function scope(Builder $query, BaseContext $context): void
    {
        if (! $context instanceof Context || ! $context->listing()) {
            return;
        }

        // Herald's own parameters, not filter[…] (Flarum takes that only through a
        // model searcher); JSON:API wants a non a-z character in their names.
        $params = $context->request->getQueryParams();
        $view = $params['herald_view'] ?? null;

        if (isset($params['herald_series'])) {
            $query->where('series_id', (int) $params['herald_series']);
        } elseif ($view === 'templates' || $view === 'archived') {
            $this->starters->ensure($context->getActor());
            $query->where('is_template', true)->when($view === 'archived', fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'));
        } else {
            $query->where('is_template', false)->whereNull('series_id');
        }

        $query->orderByDesc('id');
    }

    public function fields(): array
    {
        $date = fn (string $name, string $column) => Schema\DateTime::make($name)->property($column)->nullable();
        $full = fn (Mailing $mailing, Context $context) => ! $context->listing();

        return [
            Schema\Str::make('subject')
                ->writable()
                ->maxLength(255)
                ->get(fn (Mailing $mailing) => (string) $mailing->subject)
                ->set(fn (Mailing $mailing, ?string $value) => $mailing->subject = trim((string) $value)),
            Schema\Str::make('content')
                ->writable()
                ->nullable()
                ->visible($full)
                ->get(fn (Mailing $mailing) => $mailing->source())
                ->set(fn (Mailing $mailing, ?string $value, Context $context) => $mailing->setSource((string) $value, $context->getActor())),
            Schema\Str::make('type')
                ->writable()
                ->in([Mailing::EDITOR, Mailing::BUILDER]),
            Schema\Arr::make('blocks')
                ->writable()
                ->nullable()
                ->visible($full)
                ->get(fn (Mailing $mailing) => $mailing->blocks ?? [])
                ->set(fn (Mailing $mailing, mixed $value) => $mailing->blocks = $value === null ? null : $this->blocks->normalise($value)),
            Schema\Str::make('preheader')
                ->writable()
                ->nullable()
                ->get(fn (Mailing $mailing) => (string) $mailing->preheader)
                ->set(function (Mailing $mailing, ?string $value) {
                    $preheader = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) $value)), 0, 255);
                    $mailing->preheader = $preheader === '' ? null : $preheader;
                }),
            Schema\Arr::make('filters')
                ->writable()
                ->get(fn (Mailing $mailing) => (object) ($mailing->filters ?? []))
                ->set(fn (Mailing $mailing, mixed $value) => $mailing->filters = is_array($value) ? $value : []),
            Schema\Boolean::make('archived')
                ->writable(fn (Mailing $mailing) => (bool) $mailing->is_template)
                ->get(fn (Mailing $mailing) => $mailing->archived_at !== null)
                ->set(fn (Mailing $mailing, bool $value) => $mailing->archived_at = $value ? ($mailing->archived_at ?? Carbon::now()) : null),
            Schema\Str::make('status'),
            Schema\Boolean::make('isTemplate')->get(fn (Mailing $mailing) => (bool) $mailing->is_template),
            $date('archivedAt', 'archived_at'),
            $date('scheduledAt', 'scheduled_at'),
            Schema\Str::make('timezone')->nullable(),
            Schema\Str::make('repeat')->property('repeat_every')->nullable(),
            Schema\Integer::make('seriesId')->nullable(),
            Schema\Integer::make('skippedCount')->get(fn (Mailing $mailing) => (int) $mailing->skipped_count),
            Schema\Integer::make('recipientTotal')->get(fn (Mailing $mailing) => (int) $mailing->recipient_total),
            Schema\Integer::make('sentCount')->get(fn (Mailing $mailing) => (int) $mailing->sent_count),
            Schema\Integer::make('failedCount')->get(fn (Mailing $mailing) => (int) $mailing->failed_count),
            Schema\Str::make('creator')->nullable()->get(fn (Mailing $mailing) => $mailing->creator?->display_name),
            $date('createdAt', 'created_at'),
            $date('updatedAt', 'updated_at'),
            $date('startedAt', 'started_at'),
            $date('completedAt', 'completed_at'),
            Schema\Arr::make('outcomes')
                ->visible(fn (Mailing $mailing, Context $context) => $context->listing())
                ->get(fn (Mailing $mailing) => (object) ($this->outcomes[$mailing->id] ?? [])),
        ];
    }

    public function creating(object $model, BaseContext $context): ?object
    {
        /** @var Mailing $model */
        /** @var Context $context */
        $model->subject ??= '';
        $model->type ??= Mailing::EDITOR;
        $model->status = Mailing::DRAFT;
        $model->created_by = $context->getActor()->id;

        return $model;
    }

    public function updating(object $model, BaseContext $context): ?object
    {
        /** @var Mailing $model */
        $this->notWhileSending($model);

        return $model;
    }

    public function deleting(object $model, BaseContext $context): void
    {
        /** @var Mailing $model */
        $this->notWhileSending($model);

        // A deleted series leaves its issues as ordinary mailings, with their
        // delivery records, rather than taking them with it.
        Mailing::query()->where('series_id', $model->id)->update(['series_id' => null]);
    }

    /**
     * Changing or deleting the words while they are going out would send two
     * different emails under one name, or orphan the send.
     */
    private function notWhileSending(Mailing $mailing): void
    {
        if ($mailing->isSending()) {
            throw new ValidationException(['status' => $this->translator->trans('ernestdefoe-herald.forum.errors.sending')]);
        }
    }

    /**
     * Delivery outcomes for every listed mailing, in ONE grouped query.
     *
     * @param iterable<Mailing> $mailings
     */
    private function loadOutcomes(iterable $mailings): void
    {
        $ids = [];

        foreach ($mailings as $mailing) {
            $ids[] = $mailing->id;
        }

        $this->outcomes = Action::outcomes($ids);
    }
}
