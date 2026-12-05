<?php

namespace ErnestDefoe\Herald\Tests\fixtures;

use Flarum\Database\AbstractModel;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\Post\Post;
use Flarum\User\User;

/** A notification that can be emailed, the way an extension writes one. */
class PingBlueprint implements BlueprintInterface, MailableInterface
{
    public function __construct(public Post $post, public User $actor)
    {
    }

    public function getFromUser(): ?User
    {
        return $this->actor;
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->post;
    }

    public function getData(): mixed
    {
        return null;
    }

    public static function getType(): string
    {
        return 'heraldPing';
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }

    public function getEmailViews(): array
    {
        return ['text' => 'herald-test::emails.plain.ping', 'html' => 'herald-test::emails.html.ping'];
    }

    public function getEmailSubject(TranslatorInterface $translator): string
    {
        return $translator->trans('herald-test.email.ping.subject', ['username' => $this->actor->display_name, 'title' => $this->post->discussion->title]);
    }
}
