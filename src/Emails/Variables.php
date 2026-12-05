<?php

namespace ErnestDefoe\Herald\Emails;

use Flarum\Discussion\Discussion;
use Flarum\Http\SlugManager;
use Flarum\Http\UrlGenerator;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;

/**
 * The quick tags a forum email's design can use, and their values, read from
 * the data the email was going to be rendered with: the recipient, and for a
 * notification its blueprint (who did it, to which post or discussion).
 *
 * Values are plain text. They go into the rendered design with Personaliser,
 * which escapes them, AFTER the design has become HTML, so a discussion title
 * can never become markup or a link of its own.
 *
 * Only the tags a design uses are worked out, so a design without
 * {post_excerpt} never renders a post.
 */
class Variables
{
    public const BASIC = ['member_name', 'suite_name', 'suite_url', 'settings_url'];

    public const NOTIFICATION = ['actor_name', 'actor_url', 'discussion_title', 'discussion_url', 'post_url', 'post_excerpt', 'unsubscribe_url'];

    public function __construct(
        private SettingsRepositoryInterface $settings,
        private UrlGenerator $url,
        private SlugManager $slugs,
        private Container $container,
    ) {
    }

    /** @return list<array{name: string, description: string}> */
    public static function describe(bool $notification): array
    {
        $names = $notification ? [...self::BASIC, ...self::NOTIFICATION] : self::BASIC;

        return array_map(fn ($name) => ['name' => $name, 'description' => 'ernestdefoe-herald.forum.emails.tags.'.$name], $names);
    }

    /**
     * @param array<string, mixed> $data the email view's data
     * @param list<string> $needed tag names the design uses
     *
     * @return array<string, string>
     */
    public function values(array $data, array $needed, ?string $emailKey = null): array
    {
        $user = $data['user'] ?? null;
        $blueprint = $data['blueprint'] ?? null;
        $base = $this->url->to('forum')->base();

        $values = [
            'member_name' => (string) ($data['username'] ?? ($user instanceof User ? $user->display_name : '')),
            'suite_name' => (string) $this->settings->get('forum_title'),
            'suite_url' => $base,
            'settings_url' => (string) ($data['settingsLink'] ?? $this->url->to('forum')->route('settings')),
            'unsubscribe_url' => (string) ($data['unsubscribeLink'] ?? ''),
        ];

        if ($blueprint instanceof BlueprintInterface && array_intersect($needed, self::NOTIFICATION)) {
            $values += $this->fromBlueprint($blueprint, $needed);
        }

        foreach ($this->container->make('herald.email_values') as $key => $resolver) {
            if ($emailKey === $key || $key === '*') {
                $values += array_map('strval', (array) $this->container->call($resolver, ['data' => $data]));
            }
        }

        return array_intersect_key($values, array_flip($needed)) + array_fill_keys($needed, '');
    }

    /**
     * Values for a preview: the newest post the admin can see, so the design
     * shows real-looking text, or sample words on an empty forum.
     *
     * @return array<string, string>
     */
    public function sample(User $actor): array
    {
        $post = CommentPost::query()->whereVisibleTo($actor)->with(['user', 'discussion'])->latest('id')->first();
        $base = $this->url->to('forum')->base();

        $values = [
            'member_name' => $actor->display_name,
            'suite_name' => (string) $this->settings->get('forum_title'),
            'suite_url' => $base,
            'settings_url' => $this->url->to('forum')->route('settings'),
            'unsubscribe_url' => $base.'/unsubscribe-example',
            'actor_name' => 'Maya',
            'actor_url' => $base,
            'discussion_title' => 'Welcome to the forum',
            'discussion_url' => $base,
            'post_url' => $base,
            'post_excerpt' => 'Thanks for the tip, it worked first time.',
        ];

        if ($post instanceof Post) {
            $values = array_merge($values, array_filter($this->fromPost($post, self::NOTIFICATION)));

            if ($post->user) {
                $values['actor_name'] = $post->user->display_name;
                $values['actor_url'] = $this->userUrl($post->user);
            }
        }

        return $values;
    }

    /**
     * @param list<string> $needed
     *
     * @return array<string, string>
     */
    private function fromBlueprint(BlueprintInterface $blueprint, array $needed): array
    {
        $values = [];
        $actor = $blueprint->getFromUser();

        if ($actor) {
            $values['actor_name'] = $actor->display_name;
            $values['actor_url'] = $this->userUrl($actor);
        }

        $subject = $blueprint->getSubject();

        if ($subject instanceof Post) {
            $values += $this->fromPost($subject, $needed);
        } elseif ($subject instanceof Discussion) {
            $values += $this->fromDiscussion($subject);
        } elseif ($subject instanceof User && ! $actor) {
            $values['actor_name'] = $subject->display_name;
            $values['actor_url'] = $this->userUrl($subject);
        }

        return $values;
    }

    /**
     * @param list<string> $needed
     *
     * @return array<string, string>
     */
    private function fromPost(Post $post, array $needed): array
    {
        $values = $post->discussion ? $this->fromDiscussion($post->discussion) : [];
        $values['post_url'] = $post->discussion
            ? $this->url->to('forum')->route('discussion', ['id' => $this->slugs->forResource(Discussion::class)->toSlug($post->discussion), 'near' => $post->number])
            : '';

        if (in_array('post_excerpt', $needed, true) && $post instanceof CommentPost) {
            // Plain text: tags out AND entities decoded, or Personaliser's
            // escaping would show "&gt;" to the reader (found on dev).
            $text = html_entity_decode(strip_tags($post->formatContent()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $values['post_excerpt'] = Str::limit(trim((string) preg_replace('/\s+/u', ' ', $text)), 300);
        }

        return $values;
    }

    /** @return array<string, string> */
    private function fromDiscussion(Discussion $discussion): array
    {
        return [
            'discussion_title' => (string) $discussion->title,
            'discussion_url' => $this->url->to('forum')->route('discussion', ['id' => $this->slugs->forResource(Discussion::class)->toSlug($discussion)]),
        ];
    }

    private function userUrl(User $user): string
    {
        return $this->url->to('forum')->route('user', ['username' => $this->slugs->forResource(User::class)->toSlug($user)]);
    }

    /**
     * The tag names a design uses, from its stored blocks.
     *
     * @return list<string>
     */
    public static function used(mixed $blocks): array
    {
        preg_match_all('/(?:\{|%7B)([a-z_]{2,40})(?:\}|%7D)/i', (string) json_encode($blocks), $m);

        return array_values(array_unique(array_map('strtolower', $m[1])));
    }
}
