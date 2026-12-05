<?php

namespace ErnestDefoe\Herald\Api;

use ErnestDefoe\Herald\Builder\Blocks;
use ErnestDefoe\Herald\Emails\Brand;
use ErnestDefoe\Herald\Emails\Catalog;
use ErnestDefoe\Herald\Emails\EmailRevision;
use ErnestDefoe\Herald\Emails\EmailSeen;
use ErnestDefoe\Herald\Emails\EmailTemplate;
use ErnestDefoe\Herald\Emails\Overrides;
use ErnestDefoe\Herald\Emails\Preview;
use ErnestDefoe\Herald\Emails\Wording;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Foundation\ValidationException;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tobyz\JsonApiServer\Context as BaseContext;
use Tobyz\JsonApiServer\Exception\NotFoundException;

/**
 * `herald-email-templates`: an admin's changes to one forum email in one
 * language. Creating one customises the email, deleting it resets it.
 *
 * Plus the screens' actions: the catalogue of every email, a preview and a
 * test send of unsaved changes, restoring an earlier version, and branding.
 * Admins only, all of it.
 *
 * @extends AbstractDatabaseResource<EmailTemplate>
 */
class EmailTemplateResource extends AbstractDatabaseResource
{
    /** Every block a forum email can use. Discussion lists belong to newsletters. */
    public const BLOCK_TYPES = ['hero', 'text', 'image', 'imageText', 'button', 'buttons', 'divider', 'spacer', 'social', 'signoff', 'html'];

    private bool $wordingChanged = true;

    public function __construct(
        private Catalog $catalog,
        private Overrides $overrides,
        private Wording $wording,
        private Blocks $blocks,
        private Preview $preview,
        private Brand $brand,
        private SettingsRepositoryInterface $settings,
        private Mailer $mailer,
        private TranslatorInterface $translator,
    ) {
    }

    public function type(): string
    {
        return 'herald-email-templates';
    }

    public function model(): string
    {
        return EmailTemplate::class;
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Endpoint::make('herald.emails.catalog')
                ->route('GET', '/catalog')
                ->admin()
                ->action(fn () => $this->catalogue()),
            Endpoint\Endpoint::make('herald.emails.preview')
                ->route('POST', '/preview')
                ->admin()
                ->action(fn (Context $context) => $this->previewFor($context)),
            Endpoint\Endpoint::make('herald.emails.test')
                ->route('POST', '/test')
                ->admin()
                ->action(fn (Context $context) => $this->sendTest($context)),
            Endpoint\Endpoint::make('herald.emails.brand')
                ->route('POST', '/brand')
                ->admin()
                ->action(fn (Context $context) => $this->saveBrand($context)),
            Endpoint\Endpoint::make('herald.emails.restore')
                ->route('POST', '/{id}/restore')
                ->admin()
                ->action(fn (Context $context) => $this->restore($context)),
            Endpoint\Show::make()->admin(),
            Endpoint\Create::make()->admin(),
            Endpoint\Update::make()->admin(),
            Endpoint\Delete::make()->admin(),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('emailKey')
                ->writableOnCreate()
                ->requiredOnCreate()
                ->maxLength(190),
            Schema\Str::make('locale')
                ->writableOnCreate()
                ->nullable()
                ->regex('/^([a-z]{2,3}(_[A-Za-z]{2,4})?)?$/')
                ->set(fn (EmailTemplate $template, ?string $value) => $template->locale = (string) $value),
            Schema\Arr::make('texts')
                ->writable()
                ->nullable(),
            Schema\Arr::make('blocks')
                ->writable()
                ->nullable(),
            Schema\Boolean::make('enabled')
                ->writable(),
            Schema\Boolean::make('originalChanged')
                ->get(fn (EmailTemplate $template) => $this->originalChanged($template)),
            Schema\DateTime::make('updatedAt'),
            Schema\Arr::make('revisions')
                ->get(fn (EmailTemplate $template) => $template->revisions()->limit(EmailTemplate::HISTORY)->get(['id', 'created_at', 'texts', 'blocks'])->map(fn (EmailRevision $revision) => [
                    'id' => $revision->id,
                    'createdAt' => $revision->created_at->toIso8601String(),
                    'design' => (bool) $revision->blocks,
                    'texts' => count($revision->texts ?? []),
                ])->all()),
        ];
    }

    public function saving(object $model, BaseContext $context): ?object
    {
        /** @var EmailTemplate $model */
        /** @var Context $context */
        $model->locale = (string) $model->locale;
        $email = $this->catalog->find($model->email_key);

        if (! $email) {
            throw new ValidationException(['emailKey' => $this->translator->trans('ernestdefoe-herald.forum.emails.errors.unknown_email')]);
        }

        if (! $model->exists && EmailTemplate::query()->where('email_key', $model->email_key)->where('locale', $model->locale)->exists()) {
            throw new ValidationException(['locale' => $this->translator->trans('ernestdefoe-herald.forum.emails.errors.already_customized')]);
        }

        $model->texts = $this->wording->normalise($email, $model->texts, $model->locale) ?: null;

        if ($model->blocks !== null) {
            if (! $email['views']) {
                throw new ValidationException(['blocks' => $this->translator->trans('ernestdefoe-herald.forum.emails.errors.no_design')]);
            }

            $model->blocks = $this->blocks->normalise($model->blocks, self::BLOCK_TYPES) ?: null;
        }

        // Wording lives in the translations: only a change to it needs them rebuilt.
        $this->wordingChanged = ! $model->exists || $model->isDirty(['texts', 'enabled']);

        if ($model->exists && $model->isDirty(['texts', 'blocks', 'enabled'])) {
            $model->remember($context->getActor()->id);
        }

        $model->enabled ??= true;
        $model->original_hash = $email['hash'];
        $model->updated_by = $context->getActor()->id;

        return $model;
    }

    public function saved(object $model, BaseContext $context): ?object
    {
        $this->refresh($this->wordingChanged);

        return $model;
    }

    public function deleted(object $model, BaseContext $context): void
    {
        /** @var EmailTemplate $model */
        $this->refresh(! empty($model->texts));
    }

    /** Forget the override map and build it again now, so the next email sent doesn't. */
    private function refresh(bool $wording): void
    {
        $this->overrides->forget($wording);
        $this->overrides->map();
    }

    /** @return array{sent: bool, to: string} */
    private function sendTest(Context $context): array
    {
        $email = $this->previewFor($context);
        $actor = $context->getActor();

        $this->mailer->send(['html' => new HtmlString($email['html']), 'text' => new HtmlString($email['text'])], [], function (Message $message) use ($actor, $email) {
            $message->to($actor->email, $actor->display_name)->subject('[Test] '.$email['subject']);
        });

        return ['sent' => true, 'to' => $actor->email];
    }

    /** @return array{enabled: bool, brand: array<string, mixed>} */
    private function saveBrand(Context $context): array
    {
        $body = (array) $context->request->getParsedBody();

        $this->settings->set(Brand::ENABLED, ! empty($body['enabled']) ? '1' : '0');
        $this->settings->set(Brand::SETTING, json_encode($this->brand->normalise((array) ($body['brand'] ?? []))));
        $this->refresh(false);

        return ['enabled' => $this->brand->enabled(), 'brand' => $this->brand->get()];
    }

    /** Put an earlier version back; the current one becomes a version of its own. */
    private function restore(Context $context): EmailTemplate
    {
        /** @var EmailTemplate $template */
        $template = $context->model;
        $revision = EmailRevision::query()
            ->where('template_id', $template->id)
            ->find((int) Arr::get((array) $context->request->getParsedBody(), 'revision'));

        if (! $revision) {
            throw new NotFoundException();
        }

        $template->remember($context->getActor()->id);
        $template->texts = $revision->texts;
        $template->blocks = $revision->blocks;
        $template->enabled = $revision->enabled;
        $template->updated_by = $context->getActor()->id;
        $template->save();
        $this->refresh(true);

        return $template;
    }

    /** @return array<string, mixed> */
    private function catalogue(): array
    {
        $templates = EmailTemplate::query()->get(['id', 'email_key', 'locale', 'texts', 'blocks', 'enabled', 'original_hash', 'updated_at'])->groupBy('email_key');
        $seen = EmailSeen::query()->pluck('last_seen_at', 'view');
        $emails = [];
        $installed = [];

        foreach ($this->catalog->all() as $email) {
            $installed[$email['key']] = true;
            $email['templates'] = $this->summaries($templates->get($email['key'], collect()), $email['hash']);
            $email['lastSeenAt'] = $email['views'] ? $seen->get($email['views']['html'])?->toIso8601String() : null;
            $emails[] = $email;
        }

        // Changes to emails whose extension is gone: kept, never sent.
        foreach ($templates as $key => $rows) {
            if (! isset($installed[$key])) {
                $emails[] = ['key' => $key, 'kind' => 'missing', 'extension' => '', 'category' => 'missing', 'title' => (string) $key, 'views' => null, 'texts' => [], 'tags' => [], 'required' => [], 'templates' => $this->summaries($rows, null), 'lastSeenAt' => null];
            }
        }

        return [
            'emails' => $emails,
            'locales' => $this->catalog->locales(),
            'defaultLocale' => (string) $this->settings->get('default_locale'),
            'brandEnabled' => $this->brand->enabled(),
            'brand' => $this->brand->get(),
            'blockTypes' => self::BLOCK_TYPES,
            'networks' => Blocks::NETWORKS,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function summaries(iterable $rows, ?string $hash): array
    {
        $out = [];

        foreach ($rows as $row) {
            /** @var EmailTemplate $row */
            $out[] = [
                'id' => $row->id,
                'locale' => $row->locale,
                'enabled' => $row->enabled,
                'design' => (bool) $row->blocks,
                'texts' => count($row->texts ?? []),
                'originalChanged' => $hash !== null && $row->original_hash !== null && $row->original_hash !== $hash,
                'updatedAt' => $row->updated_at?->toIso8601String(),
            ];
        }

        return $out;
    }

    private function originalChanged(EmailTemplate $template): bool
    {
        $email = $this->catalog->find($template->email_key);

        return $email && $template->original_hash && $template->original_hash !== $email['hash'];
    }

    /** @return array{subject: string, html: string, text: string} */
    private function previewFor(Context $context): array
    {
        $body = (array) $context->request->getParsedBody();
        $email = $this->catalog->find((string) ($body['emailKey'] ?? ''));

        if (! $email) {
            throw new NotFoundException();
        }

        if (array_key_exists('brandEnabled', $body)) {
            $this->overrides->previewBrand(! empty($body['brandEnabled']) ? $this->brand->normalise((array) ($body['brand'] ?? [])) : null);
        }

        $locale = is_string($body['locale'] ?? null) && preg_match('/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/', $body['locale']) ? $body['locale'] : '';
        $texts = $this->wording->normalise($email, $body['texts'] ?? null, $locale);
        $blocks = ! empty($body['blocks']) && $email['views'] ? $this->blocks->normalise($body['blocks'], self::BLOCK_TYPES) : null;

        return $this->preview->render($email, $texts, $blocks, $locale, $context->getActor());
    }
}
