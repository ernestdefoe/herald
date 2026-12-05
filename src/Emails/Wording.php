<?php

namespace ErnestDefoe\Herald\Emails;

use Flarum\Foundation\ValidationException;
use MessageFormatter;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Checks an admin's wording before it is saved, because a translation that
 * does not parse, or uses a placeholder the email never fills, makes Flarum
 * throw while sending: the email would not go out at all.
 *
 *  - only the email's own texts can be changed;
 *  - the text must be a valid message (balanced braces, known plural forms);
 *  - every placeholder must be one the original uses;
 *  - an address the original carries ({url}, {unsubscribeLink}) must stay.
 *
 * An empty text means "use the original".
 */
class Wording
{
    public const MAX = 5000;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * @param array<string, mixed> $email a Catalog entry
     *
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    public function normalise(array $email, mixed $texts, string $locale): array
    {
        if ($texts === null) {
            return [];
        }

        if (! is_array($texts)) {
            throw $this->invalid('texts_invalid', []);
        }

        $out = [];

        foreach ($texts as $id => $text) {
            if (! is_string($id) || ! isset($email['texts'][$id]) || ! is_string($text)) {
                throw $this->invalid('texts_invalid', []);
            }

            $text = trim(str_replace("\r", '', mb_substr($text, 0, self::MAX)));

            if ($text === '') {
                continue;
            }

            if (MessageFormatter::create($locale !== '' ? $locale : 'en', $text) === null) {
                throw $this->invalid('text_broken', ['key' => $id]);
            }

            $used = Catalog::placeholders($text);
            $known = Catalog::placeholders($email['texts'][$id]);

            if ($unknown = array_diff($used, $known)) {
                throw $this->invalid('text_unknown', ['key' => $id, 'tags' => $this->list($unknown)]);
            }

            if ($missing = array_diff($email['required'][$id] ?? [], $used)) {
                throw $this->invalid('text_missing', ['key' => $id, 'tags' => $this->list($missing)]);
            }

            $out[$id] = $text;
        }

        return $out;
    }

    /** @param string[] $names */
    private function list(array $names): string
    {
        return implode(', ', array_map(fn ($n) => '{'.$n.'}', $names));
    }

    private function invalid(string $key, array $params): ValidationException
    {
        return new ValidationException(['texts' => $this->translator->trans('ernestdefoe-herald.forum.emails.errors.'.$key, $params)]);
    }
}
