<?php

namespace ErnestDefoe\Herald\Emails;

use Flarum\Extension\ExtensionManager;
use Flarum\Locale\LocaleManager;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\Factory;
use Illuminate\View\FileViewFinder;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every email this forum can send, found rather than listed by hand, so an
 * extension enabled tomorrow shows up tomorrow. Three doors lead to Flarum's
 * mailer, and each is read here:
 *
 *  1. notification blueprints that implement MailableInterface (their views
 *     come from the class, without building a notification);
 *  2. wording kept in translations named `<namespace>.email.<email>.…`, which
 *     is how core's account emails and most extensions' notifications work;
 *  3. an extension's own email views, kept under an `email`/`emails` path
 *     (the rule core's mail composer uses), for mail sent without either.
 *
 * Extensions can add to or describe their entries with Extend\Herald::email().
 * Built for the admin screens and when the override map is rebuilt, never
 * while a page or an email renders.
 *
 * @phpstan-type Email array{key: string, kind: string, extension: string, category: string, title: string, views: array{html: string, text: string}|null, texts: array<string, string>, tags: list<array{name: string, description: string}>, required: array<string, list<string>>, hash: string}
 */
class Catalog
{
    /** Core text groups that are parts of every email, not emails. */
    private const SHARED = ['core.email', 'core.email.informational', 'core.email.notification'];

    private const CATEGORIES = [
        'core.email.activate_account' => 'accounts',
        'core.email.confirm_email' => 'accounts',
        'core.email.reset_password' => 'accounts',
        'core.email.send_test' => 'admin',
        'core.email.abandoned_extensions' => 'admin',
        'flarum-messages' => 'messages',
        'flarum-suspend' => 'moderation',
        'flarum-flags' => 'moderation',
        'flarum-approval' => 'moderation',
        'flarum-gdpr' => 'moderation',
        'ernestdefoe-herald' => 'newsletters',
        'ernestdefoe-digest-mail' => 'newsletters',
        'ernestdefoe-muster' => 'newsletters',
    ];

    /** @var list<Email>|null */
    private ?array $emails = null;

    public function __construct(
        private Container $container,
        private ExtensionManager $extensions,
        private TranslatorInterface $translator,
        private LocaleManager $locales,
        private Factory $views,
        private SettingsRepositoryInterface $settings,
        private LoggerInterface $log,
    ) {
    }

    /** @return list<Email> */
    public function all(): array
    {
        return $this->emails ??= $this->discover();
    }

    /** @return Email|null */
    public function find(string $key): ?array
    {
        foreach ($this->all() as $email) {
            if ($email['key'] === $key) {
                return $email;
            }
        }

        return null;
    }

    /** @return list<Email> */
    private function discover(): array
    {
        $texts = $this->textGroups();
        $emails = [];
        $claimedViews = [];

        // 1. Notification blueprints.
        foreach ($this->container->make('flarum.notification.blueprints') as $class => $drivers) {
            if (! is_string($class) || ! is_subclass_of($class, MailableInterface::class) || ! is_subclass_of($class, BlueprintInterface::class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            $views = $this->blueprintViews($reflection);
            $group = $this->subjectGroup($reflection);
            $extension = $this->owner((string) $reflection->getFileName());

            if ($views) {
                $claimedViews[$views['html']] = true;
            }

            $email = $this->make('notification:'.$class::getType(), 'notification', $extension, $views, $group ? ($texts[$group] ?? []) : []);
            $email['title'] = $this->title($email['texts'], $class::getType());
            $emails[$email['key']] = $email;

            if ($group) {
                unset($texts[$group]);
            }
        }

        // 2. Wording-only emails, and the shared parts.
        foreach ($texts as $group => $strings) {
            $extension = str_starts_with($group, 'core.') ? 'core' : explode('.', $group)[0];
            // `<ns>.email` itself holds loose pieces (a greeting, a footer line).
            $kind = in_array($group, self::SHARED, true) || substr_count($group, '.') === 1 ? 'shared' : 'text';
            $email = $this->make('text:'.$group, $kind, $extension, null, $strings);
            $email['title'] = $kind === 'shared' ? mb_strimwidth(implode(' · ', array_slice($strings, 0, 3)), 0, 120, '…') : $this->title($strings, $group);
            $emails[$email['key']] = $email;
        }

        // 3. Extension email views nothing above claimed.
        foreach ($this->extensionViews() as $html => [$text, $extension]) {
            if (! isset($claimedViews[$html])) {
                $email = $this->make('view:'.$html, 'view', $extension, ['html' => $html, 'text' => $text], []);
                $email['title'] = $html;
                $emails[$email['key']] = $email;
            }
        }

        // What extensions say about their own emails.
        foreach ($this->container->make('herald.emails') as $key => $definition) {
            $email = $emails[$key] ?? $this->make($key, isset($definition['views']) ? 'view' : 'text', (string) ($definition['extension'] ?? 'other'), $definition['views'] ?? null, []);

            foreach (['category', 'title', 'required'] as $field) {
                if (isset($definition[$field])) {
                    $email[$field] = $definition[$field];
                }
            }

            foreach ($definition['tags'] ?? [] as $name => $description) {
                $email['tags'][] = ['name' => (string) $name, 'description' => (string) $description];
            }

            $emails[$key] = $email;
        }

        $emails = array_values($emails);
        usort($emails, fn ($a, $b) => [$a['category'], $a['extension'], $a['title']] <=> [$b['category'], $b['extension'], $b['title']]);

        return $emails;
    }

    /**
     * @param array{html: string, text: string}|null $views
     * @param array<string, string> $texts
     *
     * @return Email
     */
    private function make(string $key, string $kind, string $extension, ?array $views, array $texts): array
    {
        $group = str_starts_with($key, 'text:') ? substr($key, 5) : null;

        $required = [];

        foreach ($texts as $id => $text) {
            foreach (self::placeholders($text) as $name) {
                // An address is how the email does its job: the activation
                // link, the reset link. Wording may move it, never lose it.
                if (preg_match('/url|link/i', $name)) {
                    $required[$id][] = $name;
                }
            }
        }

        return [
            'key' => $key,
            'kind' => $kind,
            'extension' => $extension,
            'category' => self::CATEGORIES[$group ?? ''] ?? self::CATEGORIES[$extension] ?? match ($kind) {
                'shared' => 'shared',
                'notification' => 'notifications',
                default => $extension === 'core' ? 'accounts' : 'other',
            },
            'title' => $key,
            'views' => $views,
            'texts' => $texts,
            'tags' => $views ? Variables::describe($kind === 'notification') : [],
            'required' => array_map(fn ($names) => array_values(array_unique($names)), $required),
            'hash' => sha1(json_encode([$views, array_map(fn ($t) => self::placeholders($t), $texts)]) ?: ''),
        ];
    }

    /**
     * The placeholders an ICU message uses: `{name}`, `{count, plural, …}`.
     *
     * @return list<string>
     */
    public static function placeholders(string $message): array
    {
        preg_match_all('/\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*[,}]/', $message, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Translations grouped into emails: `<ns>.email.<email>.<part>` belongs
     * to `<ns>.email.<email>`; a key with no part is a shared piece.
     *
     * @return array<string, array<string, string>>
     */
    private function textGroups(): array
    {
        if (! $this->translator instanceof TranslatorBagInterface) {
            return [];
        }

        $locale = (string) $this->settings->get('default_locale');
        $messages = $this->translator->getCatalogue('en')->all('messages');

        if ($locale !== '' && $locale !== 'en') {
            $messages = $this->translator->getCatalogue($locale)->all('messages') + $messages;
        }

        $groups = [];

        foreach ($messages as $id => $text) {
            if (! is_string($text) || ! preg_match('/^([a-z0-9_-]+)\.email\.([A-Za-z0-9_-]+)(\..+)?$/', (string) $id, $m)) {
                continue;
            }

            $group = isset($m[3]) ? $m[1].'.email.'.$m[2] : $m[1].'.email';
            $groups[$group][(string) $id] = $text;
        }

        ksort($groups);

        return $groups;
    }

    /** @return array{html: string, text: string}|null */
    private function blueprintViews(ReflectionClass $reflection): ?array
    {
        try {
            /** @var MailableInterface $blueprint */
            $blueprint = $reflection->newInstanceWithoutConstructor();
            $views = $blueprint->getEmailViews();
        } catch (\Throwable $e) {
            // A blueprint that needs its constructor to name its views; it is
            // still listed, for its wording.
            $this->log->debug('Herald lists '.$reflection->getName().' without a design: '.$e->getMessage());

            return null;
        }

        return isset($views['html'], $views['text']) && is_string($views['html']) && is_string($views['text'])
            ? ['html' => $views['html'], 'text' => $views['text']]
            : null;
    }

    /** The text group a blueprint's subject comes from, read from its source. */
    private function subjectGroup(ReflectionClass $reflection): ?string
    {
        $file = (string) $reflection->getFileName();
        $source = $file !== '' && is_readable($file) ? (string) file_get_contents($file) : '';

        return preg_match("/['\"]([a-z0-9_-]+\\.email\\.[A-Za-z0-9_-]+)\\.[A-Za-z0-9_.-]*subject['\"]/", $source, $m) ? $m[1] : null;
    }

    /** @param array<string, string> $texts */
    private function title(array $texts, string $fallback): string
    {
        foreach ($texts as $id => $text) {
            if (str_ends_with($id, '.subject')) {
                return $text;
            }
        }

        // No subject of its own (a piece of wording another email uses): its first text says more than its key.
        return $texts ? mb_strimwidth(implode(' · ', array_slice($texts, 0, 3)), 0, 120, '…') : $fallback;
    }

    /**
     * Email views in enabled extensions' namespaces, html => [text, extension].
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function extensionViews(): array
    {
        $finder = $this->views->getFinder();

        if (! $finder instanceof FileViewFinder) {
            return [];
        }

        $enabled = $this->extensions->getEnabledExtensions();
        $found = [];

        foreach ($finder->getHints() as $namespace => $paths) {
            if (! isset($enabled[$namespace]) || $namespace === 'ernestdefoe-herald') {
                continue;
            }

            foreach ((array) $paths as $path) {
                foreach (['email', 'emails'] as $folder) {
                    foreach (glob($path.'/'.$folder.'/html/*.blade.php') ?: [] as $file) {
                        $name = basename($file, '.blade.php');
                        $html = $namespace.'::'.$folder.'.html.'.$name;
                        $text = $namespace.'::'.$folder.'.plain.'.$name;

                        if (is_file($path.'/'.$folder.'/plain/'.$name.'.blade.php')) {
                            $found[$html] = [$text, $namespace];
                        }
                    }
                }
            }
        }

        return $found;
    }

    private function owner(string $file): string
    {
        $file = (string) realpath($file);

        foreach ($this->extensions->getEnabledExtensions() as $id => $extension) {
            if (str_starts_with($file, (string) realpath($extension->getPath()).DIRECTORY_SEPARATOR)) {
                return (string) $id;
            }
        }

        return 'core';
    }

    /** @return array<string, string> code => name */
    public function locales(): array
    {
        return $this->locales->getLocales();
    }
}
