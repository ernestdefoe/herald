<x-mail::plain.notification>
    <x-slot:body>
{!! $translator->trans('herald-test.email.ping.plain.body', ['username' => $blueprint->actor->display_name, 'title' => $blueprint->post->discussion->title]) !!}
    </x-slot:body>
</x-mail::plain.notification>
