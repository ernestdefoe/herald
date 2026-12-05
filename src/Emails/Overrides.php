<?php

namespace ErnestDefoe\Herald\Emails;

use Flarum\Locale\LocaleManager;
use Flarum\Locale\Translator;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Symfony\Component\Translation\MessageCatalogueInterface;

/**
 * What to change in outgoing mail, kept in the cache so sending an email
 * costs no database query, overridden or not.
 *
 *   views:  email view name => locale ('' = every language) => the design
 *   brand:  the branding, or null when Herald's layout is off
 *
 * Rebuilt from the database the first time it is needed after a save. Read on
 * every mail view lookup rather than once per process, so a queue worker sees
 * a change without being restarted.
 */
class Overrides
{
    public const CACHE_KEY = 'ernestdefoe-herald.email_overrides';

    public function __construct(
        private Cache $cache,
        private SettingsRepositoryInterface $settings,
        private Brand $brand,
        private Container $container,
    ) {
    }

    /**
     * @return array{views: array<string, array<string, array{key: string, part: string, blocks: list<array<string, mixed>>}>>, brand: array<string, mixed>|null}
     */
    public function map(): array
    {
        return $this->cache->rememberForever(self::CACHE_KEY, fn () => $this->build());
    }

    /** The design for a view in a language, or null to send it as it is. */
    public function design(string $view, string $locale): ?array
    {
        $views = $this->map()['views'][$view] ?? null;

        return $views ? ($views[$locale] ?? $views[explode('_', $locale)[0]] ?? $views[''] ?? null) : null;
    }

    /** @var array{0: array<string, mixed>|null}|null branding being previewed, unsaved */
    private ?array $preview = null;

    /** @return array<string, mixed>|null */
    public function brand(): ?array
    {
        return $this->preview ? $this->preview[0] : $this->map()['brand'];
    }

    /**
     * For the rest of this request, frame emails with this branding (null:
     * none), so the branding screen previews what it has not saved yet.
     *
     * @param array<string, mixed>|null $brand
     */
    public function previewBrand(?array $brand): void
    {
        $this->preview = [$brand];
    }

    /**
     * Forget the map. When wording changed, also tell every server to rebuild
     * its translations (Flarum's revision stamp) and every queue worker to
     * restart after its current job, since a worker keeps the translations it
     * loaded at start.
     */
    public function forget(bool $wording): void
    {
        $this->cache->forget(self::CACHE_KEY);

        if ($wording) {
            $this->settings->set(LocaleManager::REVISION_STAMP_KEY, (string) microtime(true));
            $this->cache->forever('illuminate:queue:restart', time());

            // And this process: adding a source to the fallback language
            // drops every catalogue it holds, so a test sent right after a
            // save already uses the new wording.
            $translator = $this->container->make('translator');

            if ($translator instanceof Translator) {
                $translator->addResource(TranslationLoader::FORMAT, 'herald', 'en', 'messages'.MessageCatalogueInterface::INTL_DOMAIN_SUFFIX);
            }
        }
    }

    private function build(): array
    {
        $views = [];

        $templates = EmailTemplate::query()
            ->where('enabled', true)
            ->whereNotNull('blocks')
            ->get(['email_key', 'locale', 'blocks']);

        if ($templates->isNotEmpty()) {
            // Built lazily: the catalogue reads the view factory, which owns the finder that uses this.
            $catalog = $this->container->make(Catalog::class);

            foreach ($templates as $template) {
                $email = $catalog->find($template->email_key);

                if (! $email || ! $email['views'] || ! $template->blocks) {
                    continue; // its extension is not enabled, or it has no views to replace
                }

                foreach (['html', 'text'] as $part) {
                    $views[$email['views'][$part]][$template->locale] = [
                        'key' => $template->email_key,
                        'part' => $part,
                        'blocks' => $template->blocks,
                    ];
                }
            }
        }

        return ['views' => $views, 'brand' => $this->brand->enabled() ? $this->brand->get() : null];
    }
}
