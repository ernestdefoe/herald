<?php

namespace ErnestDefoe\Herald\Emails;

use Flarum\Locale\Translator;
use Flarum\Mail\MailFormatter;
use Flarum\Mail\SafeSubstitution;
use Flarum\User\User;
use Illuminate\Contracts\View\Factory;
use Illuminate\Support\HtmlString;
use MessageFormatter;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An email as the admin is editing it, unsaved, with sample values: subject,
 * HTML and plain text. The test send mails exactly this.
 *
 * A design renders through the same code a real send uses. Wording alone is
 * shown the way core renders it: the message filled with held-back values,
 * converted from Markdown, then the values put back, escaped.
 */
class Preview
{
    /** Sample values for a text's own placeholders, by the names extensions use. */
    private const SAMPLE = [
        'actor_name' => ['username', 'displayname', 'display_name', 'actor', 'name', 'user_display_name', 'from'],
        'discussion_title' => ['title', 'discussion', 'discussion_title', 'subject'],
        'post_url' => ['url', 'link', 'post_url', 'discussion_url', 'actionurl'],
        'suite_name' => ['forum', 'forumtitle', 'forum_title'],
        'suite_url' => ['forumurl', 'forum_url'],
        'post_excerpt' => ['content', 'excerpt', 'body', 'message', 'reason'],
    ];

    public function __construct(
        private EmailRenderer $renderer,
        private Variables $variables,
        private TranslatorInterface $translator,
        private Factory $views,
        private MailFormatter $formatter,
    ) {
    }

    /**
     * @param array<string, mixed> $email a Catalog entry
     * @param array<string, string> $texts the admin's wording, unsaved
     * @param list<array<string, mixed>>|null $blocks the admin's design, unsaved
     *
     * @return array{subject: string, html: string, text: string}
     */
    public function render(array $email, array $texts, ?array $blocks, string $locale, User $actor): array
    {
        $previous = $this->translator->getLocale();

        if ($locale !== '' && $this->translator instanceof Translator) {
            $this->translator->setLocale($locale);
        }

        try {
            $values = $this->variables->sample($actor);
            $strings = $texts + $email['texts'];
            $data = [
                'user' => $actor,
                'username' => $actor->display_name,
                'userEmail' => $actor->email,
                'unsubscribeLink' => $email['kind'] === 'notification' ? $values['unsubscribe_url'] : null,
                'settingsLink' => $values['settings_url'],
                'type' => str_starts_with($email['key'], 'notification:') ? substr($email['key'], 13) : '',
            ];

            $subject = $this->part($strings, ['subject'], $values, false) ?: $email['title'];

            if ($blocks) {
                $html = $this->renderer->design($email['key'], $blocks, $data, 'html', $values);
                $text = $this->renderer->design($email['key'], $blocks, $data, 'text', $values);
            } else {
                $body = $this->part($strings, ['html.body', 'body', 'body_intro'], $values, true);
                $plain = $this->part($strings, ['plain.body', 'body', 'body_intro'], $values, false);
                $html = $this->views->make('ernestdefoe-herald::email.forum', ['heraldBody' => new HtmlString($body), 'heraldDir' => Brand::rtl($this->translator->getLocale()) ? 'rtl' : 'ltr'] + $data)->render();
                $text = $this->views->make('ernestdefoe-herald::email.forum_plain', ['heraldText' => $plain] + $data)->render();
            }
        } finally {
            if ($this->translator instanceof Translator) {
                $this->translator->setLocale($previous);
            }
        }

        return [
            'subject' => SafeSubstitution::restore($subject, escape: false),
            'html' => SafeSubstitution::restore($html),
            'text' => trim(SafeSubstitution::restore($text, escape: false))."\n",
        ];
    }

    /**
     * The first of these parts the email has, filled with sample values.
     *
     * @param array<string, string> $strings
     * @param string[] $suffixes
     * @param array<string, string> $values
     */
    private function part(array $strings, array $suffixes, array $values, bool $html): string
    {
        foreach ($suffixes as $suffix) {
            foreach ($strings as $id => $text) {
                if (! str_ends_with($id, '.'.$suffix)) {
                    continue;
                }

                $params = [];

                foreach (Catalog::placeholders($text) as $name) {
                    $params[$name] = $this->sample($name, $values);
                }

                $formatted = MessageFormatter::formatMessage($this->translator->getLocale(), $text, $html ? SafeSubstitution::mark($params) : $params);

                if ($formatted === false) {
                    return '';
                }

                return $html ? $this->formatter->convert($formatted) : $formatted;
            }
        }

        return '';
    }

    /** @param array<string, string> $values */
    private function sample(string $name, array $values): string
    {
        $lower = strtolower($name);

        if (str_contains($lower, 'count') || str_contains($lower, 'number')) {
            return '3';
        }

        foreach (self::SAMPLE as $tag => $names) {
            if (in_array($lower, $names, true) || $lower === $tag) {
                return $values[$tag] ?? $name;
            }
        }

        // The names extensions give their own: replier_display_name,
        // discussion_title, tag_name, unsubscribeLink…
        return match (true) {
            str_contains($lower, 'url') || str_contains($lower, 'link') => $values['post_url'],
            str_contains($lower, 'title') => $values['discussion_title'],
            str_contains($lower, 'name') || str_contains($lower, 'user') => $values['actor_name'],
            str_contains($lower, 'forum') => $values['suite_name'],
            default => '['.$name.']',
        };
    }
}
