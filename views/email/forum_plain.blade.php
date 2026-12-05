@inject('url', 'Flarum\Http\UrlGenerator')
<x-mail::plain :greeting="false" :signoff="false">
<x-slot:content>
{!! $heraldText !!}
</x-slot:content>

<x-slot:footer>
@if (! empty($unsubscribeLink))
{!! $translator->trans('core.email.notification.footer.main_text_plain', ['email' => $user->email ?? $userEmail ?? '', 'type' => $type ?? '', 'forumTitle' => $settings->get('forum_title')]) !!}

{!! $translator->trans('core.email.notification.footer.unsubscribe_text_plain', ['unsubscribeLink' => $unsubscribeLink]) !!}

{!! $translator->trans('core.email.notification.footer.settings_text_plain', ['settingsLink' => $settingsLink ?? $url->to('forum')->route('settings')]) !!}
@elseif (! empty($userEmail))
{!! $translator->trans('core.email.informational.footer_plain', ['userEmail' => $userEmail, 'forumTitle' => $settings->get('forum_title')]) !!}
@endif
</x-slot:footer>
</x-mail::plain>
