{{--
  Herald's branded layout. When branding is on it stands in for core's
  `mail::html`, so every email the forum sends (notifications, account mail,
  newsletters) is framed the same way. Same slots and switches as core's:
  header, content, footer, greeting, signoff.

  Tables and inline styles, the dialect inboxes read; every background is set
  with its text colour, so a client's dark mode inverts the pair together.
--}}
@inject('url', 'Flarum\Http\UrlGenerator')
@php
    $c = $heraldBrand['colors'];
    $font = \ErnestDefoe\Herald\Emails\Brand::FONTS[$heraldBrand['font']];
    $width = $heraldBrand['width'];
    $start = $heraldDir === 'rtl' ? 'right' : 'left';
    // Gmail drops <html dir>, so every table and cell that holds text says it
    // again, as an attribute and inline: a right-to-left email keeps its
    // punctuation and embedded English words in place.
    $flow = 'direction:'.$heraldDir.';text-align:'.$start.';';
    $forumTitle = $settings->get('forum_title');
@endphp
@php ob_start(); @endphp
<!DOCTYPE html>
<html lang="{{ $translator->getLocale() }}" dir="{{ $heraldDir }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>{{ $title ?? $forumTitle }}</title>
    <style>
        a { color: {{ $c['link'] }}; }
        .herald-content h1, .herald-content h2, .herald-content h3 { color: {{ $c['text'] }}; line-height: 1.3; }
        .content-preview { background-color: {{ $c['page'] }}; color: {{ $c['text'] }}; padding: 14px 16px; margin: 16px 0; border-{{ $start }}: 3px solid {{ $c['button'] }}; }
        @media only screen and (max-width: 620px) { .herald-shell { padding: 0 !important; } .herald-pad { padding-left: 16px !important; padding-right: 16px !important; } }
    </style>
</head>
<body style="margin:0;padding:0;background-color:{{ $c['page'] }};">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{{ $c['page'] }}" style="background-color:{{ $c['page'] }};">
    <tr>
        <td align="center" class="herald-shell" style="padding:24px 12px;">
            <table role="presentation" dir="{{ $heraldDir }}" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{{ $c['background'] }}" style="max-width:{{ $width }}px;table-layout:fixed;background-color:{{ $c['background'] }};font-family:{{ $font }};color:{{ $c['text'] }};{{ $flow }}">
                <tr>
                    <td dir="{{ $heraldDir }}" class="herald-pad" bgcolor="{{ $c['header'] }}" style="{{ $flow }}padding:18px 24px;background-color:{{ $c['header'] }};color:{{ $c['headerText'] }};">
                        <a href="{{ $url->to('forum')->base() }}" style="color:{{ $c['headerText'] }};text-decoration:none;font-size:20px;font-weight:700;">
                            @if ($heraldLogo)
                                <img src="{{ $heraldLogo['url'] }}" alt="{{ $forumTitle }}"@if ($heraldLogo['width']) width="{{ $heraldLogo['width'] }}" height="{{ $heraldLogo['height'] }}"@endif style="display:block;border:0;height:auto;max-width:100%;max-height:60px;">
                            @else
                                {{ $forumTitle }}
                            @endif
                        </a>
                        @if ($heraldBrand['tagline'] !== '')
                            <div style="margin-top:4px;font-size:13px;color:{{ $c['headerText'] }};">{{ $heraldBrand['tagline'] }}</div>
                        @endif
                    </td>
                </tr>
                @if (trim((string) ($header ?? '')) !== '')
                    <tr><td dir="{{ $heraldDir }}" class="herald-pad herald-content" style="{{ $flow }}padding:24px 24px 0;font-size:16px;color:{{ $c['text'] }};">{{ $header }}</td></tr>
                @endif
                <tr>
                    <td dir="{{ $heraldDir }}" class="herald-pad herald-content" style="{{ $flow }}padding:20px 24px;font-size:15px;line-height:1.6;color:{{ $c['text'] }};overflow-wrap:anywhere;word-break:break-word;">
                        @if (! isset($greeting) || $greeting !== false)
                            <p>{!! $translator->trans('core.email.greeting', ['displayName' => $username ?? '']) !!}</p>
                        @endif
                        {{ $content ?? '' }}
                        @if (! isset($signoff) || $signoff !== false)
                            <p style="margin-top:20px;">{!! $translator->trans('core.email.signoff', ['forumTitle' => $forumTitle]) !!}</p>
                        @endif
                    </td>
                </tr>
                <tr>
                    <td dir="{{ $heraldDir }}" class="herald-pad" style="{{ $flow }}padding:16px 24px 20px;border-top:1px solid {{ $c['page'] }};font-size:12px;line-height:1.5;color:{{ $c['text'] }};overflow-wrap:anywhere;word-break:break-word;">
                        {{ $footer ?? '' }}
                        {!! $heraldFooter !!}
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
{{-- Inline the rules above, for clients that drop <style> (Gmail's app with other accounts). --}}
@php echo $heraldInline(ob_get_clean()); @endphp
