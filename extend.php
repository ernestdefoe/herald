<?php

/*
 * Herald — bulk email for Flarum, the way Invision Community does it.
 */

use ErnestDefoe\Herald\Api;
use ErnestDefoe\Herald\Console\ProcessCommand;
use ErnestDefoe\Herald\HeraldServiceProvider;
use ErnestDefoe\Herald\Http\ConfirmController;
use ErnestDefoe\Herald\Http\UnsubscribeController;
use ErnestDefoe\Herald\OptOut;
use ErnestDefoe\Herald\Settings;
use Flarum\Api\Context;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        /** The staff pages are lazy chunks; Flarum only publishes them from a declared directory. */
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->css(__DIR__.'/less/forum.less')
        ->route('/herald', 'herald')
        ->route('/herald/new', 'herald.new')
        ->route('/herald/{id:\d+}', 'herald.edit')
        // Every email the forum sends (admins only).
        ->route('/herald/emails', 'herald.emails')
        ->route('/herald/emails/edit', 'herald.emails.edit')
        ->route('/herald/branding', 'herald.branding'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less'),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\View())
        ->namespace('ernestdefoe-herald', __DIR__.'/views'),

    (new Extend\ServiceProvider())
        ->register(HeraldServiceProvider::class),

    new Extend\ApiResource(Api\EmailTemplateResource::class),

    // Staff mailings and the newsletter's subscribers; every action on them
    // (send, schedule, test, export, the guest signup…) is an endpoint of these.
    new Extend\ApiResource(Api\MailingResource::class),
    new Extend\ApiResource(Api\SubscriberResource::class),

    (new Extend\Routes('forum'))
        ->get('/herald/unsubscribe/{user:\d+}/{token}', 'herald.unsubscribe', UnsubscribeController::class)
        ->post('/herald/unsubscribe/{user:\d+}/{token}', 'herald.unsubscribe.post', UnsubscribeController::class)
        ->get('/herald/unsubscribe/s/{subscriber:\d+}/{token}', 'herald.unsubscribe.guest', UnsubscribeController::class)
        ->post('/herald/unsubscribe/s/{subscriber:\d+}/{token}', 'herald.unsubscribe.guest.post', UnsubscribeController::class)
        ->get('/herald/confirm/{subscriber:\d+}/{token}', 'herald.confirm', ConfirmController::class)
        ->post('/herald/confirm/{subscriber:\d+}/{token}', 'herald.confirm.post', ConfirmController::class),

    // The signed token in the address is the proof on these, and a mail
    // client's one-click request carries no session.
    (new Extend\Csrf())
        ->exemptRoute('herald.unsubscribe.post')
        ->exemptRoute('herald.unsubscribe.guest.post')
        ->exemptRoute('herald.confirm.post'),

    (new Extend\Console())
        ->command(ProcessCommand::class)
        ->schedule(ProcessCommand::class, function ($event) {
            $event->everyMinute()->withoutOverlapping();
        }),

    (new Extend\Settings())
        ->default(Settings::BATCH_SIZE, Settings::DEFAULT_BATCH_SIZE)
        ->default(Settings::BATCH_DELAY, Settings::DEFAULT_BATCH_DELAY)
        ->default(Settings::GUEST_SIGNUP, true),

    (new Extend\ApiResource(Resource\ForumResource::class))
        ->fields(fn () => [
            Schema\Boolean::make('canSendHeraldMail')
                ->get(fn ($forum, Context $context) => $context->getActor()->hasPermission(Settings::PERMISSION)),
            // The signup widget: only the copy an admin has changed (the rest
            // are translations), and whether guests may sign up. A few bytes.
            Schema\Arr::make('heraldSignup')
                ->get(function () {
                    $settings = resolve(SettingsRepositoryInterface::class);

                    return array_filter([
                        'title' => trim((string) $settings->get(Settings::WIDGET_TITLE)),
                        'text' => trim((string) $settings->get(Settings::WIDGET_TEXT)),
                        'button' => trim((string) $settings->get(Settings::WIDGET_BUTTON)),
                        'guests' => $settings->get(Settings::GUEST_SIGNUP) !== '0',
                    ]);
                }),
        ]),

    // The member's own switch, on their Settings page. Only they can see or
    // change it — an admin turning it back on for somebody would be exactly
    // the consent problem it exists to prevent.
    (new Extend\ApiResource(Resource\UserResource::class))
        ->fields(fn () => [
            Schema\Boolean::make('heraldSubscribed')
                // Only in the member's own /api/users/{id} (the Settings page
                // asks for it), not in the copy of them every page carries:
                // it is a lookup in Herald's own table (OptOut).
                ->visible(fn (User $user, Context $context) => $context->getActor()->id === $user->id && ($context->showing(Resource\UserResource::class) || $context->updating(Resource\UserResource::class)))
                ->writable(fn (User $user, Context $context) => $context->getActor()->id === $user->id)
                // An account still being created has no id and no opt-out yet: it is subscribed.
                ->get(fn (User $user) => $user->id === null || OptOut::subscribed($user->id))
                ->set(fn () => null)
                ->save(fn (User $user, $value) => OptOut::set($user->id, (bool) $value)),
        ]),
];
