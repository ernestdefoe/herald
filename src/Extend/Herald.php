<?php

namespace ErnestDefoe\Herald\Extend;

use ErnestDefoe\Herald\Filter\Filter;
use ErnestDefoe\Herald\Tag\TagProvider;
use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;

/**
 * How another extension adds quick tags or recipient filters:
 *
 *     (new \ErnestDefoe\Herald\Extend\Herald())
 *         ->tags(MyTags::class)
 *         ->filter(MyFilter::class)
 *         // Describe one of your emails on Herald's Forum emails page:
 *         ->email('notification:courseCertificate', [
 *             'category' => 'notifications',
 *             'title' => 'Course certificate issued',
 *             'tags' => ['course_title' => 'my-ext.herald.course_title'],
 *         ], MyCertificateValues::class),
 *
 * Wrap it in `Extend\Conditional` keyed on `ernestdefoe-herald` so your
 * extension still boots when Herald is not installed.
 */
class Herald implements ExtenderInterface
{
    private array $tags = [];
    private array $filters = [];
    private array $emails = [];
    private array $values = [];

    /**
     * @param class-string<TagProvider> $provider
     */
    public function tags(string $provider): self
    {
        $this->tags[] = $provider;

        return $this;
    }

    /**
     * @param class-string<Filter> $filter
     */
    public function filter(string $filter): self
    {
        $this->filters[] = $filter;

        return $this;
    }

    /**
     * Describe a forum email, or add one Herald cannot find on its own.
     *
     * $key is the email's key on the Forum emails page: `notification:<type>`
     * for a notification, `view:<html view name>` for an email you send
     * yourself. $definition may set `category`, `title`, `required` and, for
     * an email Herald does not find, `views` (['html' => …, 'text' => …]).
     * `tags` lists quick tags for its design, name => translation key of a
     * short description; $values is an invokable class or callable given
     * `array $data` (the email view's data) that returns name => text.
     *
     * @param array<string, mixed> $definition
     * @param callable|class-string|null $values
     */
    public function email(string $key, array $definition = [], callable|string|null $values = null): self
    {
        $this->emails[$key] = $definition;

        if ($values !== null) {
            $this->values[$key] = $values;
        }

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $emails = array_map(fn (array $definition) => $definition + ['extension' => $extension?->getId() ?? 'other'], $this->emails);

        $container->extend('herald.emails', fn (array $existing) => array_merge($existing, $emails));
        $container->extend('herald.email_values', fn (array $existing) => array_merge($existing, $this->values));
        $container->extend('herald.tags', fn (array $tags) => array_merge($tags, $this->tags));
        $container->extend('herald.filters', fn (array $filters) => array_merge($filters, $this->filters));
    }
}
