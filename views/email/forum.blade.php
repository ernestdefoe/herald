@inject('url', 'Flarum\Http\UrlGenerator')
{{--
  A redesigned forum email: the admin's blocks inside the forum's email layout
  (Herald's branded one when branding is on), with the footer the email would
  have had: for a notification, why it was sent and how to unsubscribe.
--}}
<x-mail::html :greeting="false" :signoff="false">
    <x-slot:content>
        <div class="herald-built" dir="{{ $heraldDir }}" style="direction:{{ $heraldDir }};text-align:{{ $heraldDir === 'rtl' ? 'right' : 'left' }};">{!! $heraldBody !!}</div>
    </x-slot:content>

    <x-slot:footer>
        @if (! empty($unsubscribeLink))
            <p>{!! $formatter->convert($translator->trans('core.email.notification.footer.main_text', ['email' => $user->email ?? $userEmail ?? '', 'type' => $type ?? '', 'forumUrl' => $url->to('forum')->base(), 'forumTitle' => $settings->get('forum_title')])) !!}</p>
            <p>{!! $formatter->convert($translator->trans('core.email.notification.footer.unsubscribe_text', ['unsubscribeLink' => $unsubscribeLink])) !!}</p>
            <p>{!! $formatter->convert($translator->trans('core.email.notification.footer.settings_text', ['settingsLink' => $settingsLink ?? $url->to('forum')->route('settings')])) !!}</p>
        @elseif (! empty($userEmail))
            <p>{!! $formatter->convert($translator->trans('core.email.informational.footer', ['userEmail' => $userEmail, 'forumUrl' => $url->to('forum')->base(), 'forumTitle' => $settings->get('forum_title')])) !!}</p>
        @endif
    </x-slot:footer>
</x-mail::html>
