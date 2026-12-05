<?php

namespace ErnestDefoe\Herald;

use ErnestDefoe\Herald\Emails\EmailRenderer;
use ErnestDefoe\Herald\Emails\OverrideFinder;
use ErnestDefoe\Herald\Emails\Overrides;
use ErnestDefoe\Herald\Emails\TranslationLoader;
use ErnestDefoe\Herald\Filter\CountFilter;
use ErnestDefoe\Herald\Filter\FilterRegistry;
use ErnestDefoe\Herald\Filter\GroupFilter;
use ErnestDefoe\Herald\Filter\JoinedFilter;
use ErnestDefoe\Herald\Filter\LastVisitFilter;
use ErnestDefoe\Herald\Filter\SuspendedFilter;
use ErnestDefoe\Herald\Tag\LinkTags;
use ErnestDefoe\Herald\Tag\MemberTags;
use ErnestDefoe\Herald\Tag\SuiteTags;
use ErnestDefoe\Herald\Tag\TagRegistry;
use Flarum\Formatter\Formatter;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Locale\LocaleManager;
use Flarum\Locale\Translator;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\Factory;
use Illuminate\View\View;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class HeraldServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton('herald.tags', fn () => [
            MemberTags::class,
            SuiteTags::class,
            LinkTags::class,
        ]);

        $this->container->singleton('herald.filters', fn () => [
            GroupFilter::class,
            JoinedFilter::class,
            LastVisitFilter::class,
            fn () => CountFilter::posts(),
            fn () => CountFilter::discussions(),
            SuspendedFilter::class,
        ]);

        // Forum emails other extensions describe (Extend\Herald::email()), and
        // the values they give their own quick tags.
        $this->container->singleton('herald.emails', fn () => []);
        $this->container->singleton('herald.email_values', fn () => []);
        $this->container->singleton(EmailRenderer::class);
        $this->container->singleton(Overrides::class);
        $this->container->singleton(TranslationLoader::class);

        $this->container->singleton(TagRegistry::class, fn (Container $c) => new TagRegistry($c, $c->make('herald.tags'), $c->make(Unsubscribe\Token::class), $c->make(TranslatorInterface::class)));
        $this->container->singleton(FilterRegistry::class, fn (Container $c) => new FilterRegistry($c, $c->make('herald.filters')));
    }

    public function boot(Formatter $formatter, Factory $views): void
    {
        Mailing::setFormatter($formatter);

        $this->overrideEmailViews($views);
        $this->container->booted(fn () => $this->addEmailWording());
    }

    /**
     * Redesigned emails and the branded layout: the view finder sends their
     * names to Herald's views (see OverrideFinder). Everything is resolved on
     * first use, so a request that sends no mail builds nothing.
     */
    private function overrideEmailViews(Factory $views): void
    {
        if ($views->getFinder() instanceof OverrideFinder) {
            return;
        }

        $container = $this->container;
        $finder = new OverrideFinder($views->getFinder(), fn (string $name) => $container->make(EmailRenderer::class)->resolve($name));
        $views->setFinder($finder);

        // For every view, because an overridden email keeps its extension's
        // view NAME (that is how core's mail composer still finds it); the
        // check is on the file path, so other views cost one comparison.
        $views->composer('*', function (View $view) use ($container, $finder) {
            if (EmailRenderer::owns($view->getPath())) {
                $renderer = $container->make(EmailRenderer::class);
                $renderer->setFinder($finder);
                $renderer->compose($view);
            }
        });
    }

    /**
     * Admins' wording, as the last translation source of every language so it
     * wins. After boot, when every extension has added its own.
     */
    private function addEmailWording(): void
    {
        $locales = $this->container->make(LocaleManager::class);
        $translator = $this->container->make('translator');

        if (! $translator instanceof Translator) {
            return;
        }

        $translator->addLoader(TranslationLoader::FORMAT, $this->container->make(TranslationLoader::class));

        foreach (array_unique(['en', ...array_keys($locales->getLocales())]) as $locale) {
            $translator->addResource(TranslationLoader::FORMAT, 'herald', (string) $locale, 'messages'.MessageCatalogueInterface::INTL_DOMAIN_SUFFIX);
        }
    }
}
