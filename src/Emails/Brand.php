<?php

namespace ErnestDefoe\Herald\Emails;

use ErnestDefoe\Herald\Builder\Blocks;
use ErnestDefoe\Herald\Builder\Url;
use Flarum\Settings\SettingsRepositoryInterface;

/**
 * The branding every email shares: colours, font, width, the header's
 * tagline, a footer line and social links, and a logo per language where one
 * was uploaded. Each email keeps its own content; this is the frame around it.
 *
 * Stored as one JSON setting, always through normalise(), so the layout can
 * print any value as it is.
 */
class Brand
{
    public const SETTING = 'ernestdefoe-herald.brand';

    public const ENABLED = 'ernestdefoe-herald.brand_enabled';

    public const COLORS = [
        'header' => '#4d698e',
        'headerText' => '#ffffff',
        'button' => '#4d698e',
        'buttonText' => '#ffffff',
        'link' => '#4d698e',
        'text' => '#333333',
        'background' => '#ffffff',
        'page' => '#f3f5f8',
    ];

    public const FONTS = [
        'system' => "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif",
        'serif' => "Georgia,'Times New Roman',serif",
        'rounded' => "'Trebuchet MS','Lucida Grande',Verdana,sans-serif",
        'vazirmatn' => "Vazirmatn,Tahoma,'Segoe UI',Arial,sans-serif",
    ];

    /** Languages written right to left. */
    public const RTL = ['ar', 'fa', 'he', 'ur', 'ps', 'ku', 'ckb', 'yi', 'dv', 'sd', 'ug'];

    public function __construct(
        private SettingsRepositoryInterface $settings,
        private Url $url,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) $this->settings->get(self::ENABLED);
    }

    /** @return array<string, mixed> */
    public function get(): array
    {
        $stored = json_decode((string) $this->settings->get(self::SETTING), true);

        return $this->normalise(is_array($stored) ? $stored : []);
    }

    /** @return array<string, mixed> */
    public function normalise(array $input): array
    {
        $colors = [];

        foreach (self::COLORS as $name => $default) {
            $value = $input['colors'][$name] ?? null;
            $colors[$name] = is_string($value) && preg_match('/^#[0-9a-f]{6}$/i', $value) ? strtolower($value) : $default;
        }

        $logos = [];

        foreach (is_array($input['logos'] ?? null) ? $input['logos'] : [] as $locale => $src) {
            if (is_string($locale) && preg_match('/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/', $locale) && ($src = $this->url->image($src)) !== '') {
                $logos[$locale] = $src;
            }
        }

        $social = [];

        foreach (array_slice(is_array($input['social'] ?? null) ? array_values($input['social']) : [], 0, 14) as $item) {
            if (is_array($item) && in_array($item['network'] ?? null, Blocks::NETWORKS, true) && ($link = $this->url->link($item['url'] ?? '')) !== '') {
                $social[] = ['network' => $item['network'], 'url' => $link];
            }
        }

        return [
            'colors' => $colors,
            'font' => isset(self::FONTS[$input['font'] ?? '']) ? $input['font'] : 'system',
            'width' => max(480, min(720, (int) ($input['width'] ?? 600))),
            'tagline' => $this->text($input['tagline'] ?? '', 120),
            'footer' => $this->text($input['footer'] ?? '', 1000),
            'social' => $social,
            'logos' => $logos,
        ];
    }

    public static function rtl(string $locale): bool
    {
        return in_array(strtolower(explode('_', str_replace('-', '_', $locale))[0]), self::RTL, true);
    }

    private function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $value)), 0, $max) : '';
    }
}
