<?php

namespace ErnestDefoe\Herald\Emails;

use Psr\Log\LoggerInterface;
use Symfony\Component\Translation\Loader\LoaderInterface;
use Symfony\Component\Translation\MessageCatalogue;

/**
 * Admins' wording for forum emails, handed to Flarum's translator as one more
 * translation source, registered after every extension's so it wins.
 *
 * It is read only when a language's translations are rebuilt (Flarum keeps
 * them compiled in storage/locale), so ordinary requests and sends never
 * query it. Saving bumps Flarum's revision stamp, which rebuilds them.
 */
class TranslationLoader implements LoaderInterface
{
    public const FORMAT = 'ernestdefoe-herald';

    public function __construct(private LoggerInterface $log)
    {
    }

    public function load(mixed $resource, string $locale, string $domain = 'messages'): MessageCatalogue
    {
        $catalogue = new MessageCatalogue($locale);

        try {
            $templates = EmailTemplate::query()
                ->where('enabled', true)
                ->whereNotNull('texts')
                ->whereIn('locale', array_unique(['', $locale, explode('_', $locale)[0]]))
                ->orderBy('locale')
                ->get(['locale', 'texts']);
        } catch (\Throwable $e) {
            // Before `php flarum migrate` there is no table yet.
            $this->log->warning('Herald could not load email wording: '.$e->getMessage());

            return $catalogue;
        }

        // '' first, then the language: the more specific wording wins.
        foreach ($templates as $template) {
            $catalogue->add(array_filter((array) $template->texts, fn ($text) => is_string($text) && $text !== ''), $domain);
        }

        return $catalogue;
    }
}
