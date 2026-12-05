<x-mail::html.notification>
    <x-slot:body>
        {!! $formatter->convert($translator->trans('herald-test.email.ping.html.body', ['username' => $blueprint->actor->display_name, 'title' => $blueprint->post->discussion->title])) !!}
    </x-slot:body>
</x-mail::html.notification>
