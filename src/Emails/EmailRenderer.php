<?php

namespace ErnestDefoe\Herald\Emails;

use ErnestDefoe\Herald\Builder\BlockRenderer;
use ErnestDefoe\Herald\Builder\Blocks;
use ErnestDefoe\Herald\Builder\Markup;
use ErnestDefoe\Herald\Builder\Url;
use ErnestDefoe\Herald\Personaliser;
use Flarum\Http\UrlGenerator;
use Flarum\Mail\EmailLogo;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\View\Factory;
use Illuminate\Support\HtmlString;
use Illuminate\View\View;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

/**
 * Where a forum email meets an admin's changes, while it is being rendered.
 *
 *  - resolve(): which file a mail view name should load (OverrideFinder).
 *  - compose(): what Herald's override and branded views are given.
 *  - render(): the redesigned email itself, or, if that fails for any
 *    reason, the email's own view: a broken design never stops mail.
 */
class EmailRenderer
{
    private const OVERRIDE = __DIR__.'/../../views/email/override.blade.php';
    private const OVERRIDE_PLAIN = __DIR__.'/../../views/email/override_plain.blade.php';
    private const BRAND = __DIR__.'/../../views/email/brand.blade.php';

    private ?OverrideFinder $finder = null;

    public function __construct(
        private Overrides $overrides,
        private TranslatorInterface $translator,
        private BlockRenderer $blocks,
        private Personaliser $personaliser,
        private Variables $variables,
        private Markup $markup,
        private Seen $seen,
        private UrlGenerator $url,
        private SettingsRepositoryInterface $settings,
        private LoggerInterface $log,
        private Factory $views,
        private EmailLogo $logo,
    ) {
    }

    /** Whether a view file is one of Herald's that compose() feeds. */
    public static function owns(string $path): bool
    {
        return str_contains($path, 'views'.DIRECTORY_SEPARATOR.'email'.DIRECTORY_SEPARATOR)
            && in_array($path, [realpath(self::BRAND), realpath(self::OVERRIDE), realpath(self::OVERRIDE_PLAIN)], true);
    }

    public function setFinder(OverrideFinder $finder): void
    {
        $this->finder = $finder;
    }

    public function resolve(string $name): ?string
    {
        if ($name === 'mail::html') {
            return $this->overrides->brand() ? realpath(self::BRAND) ?: null : null;
        }

        if (str_contains($name, '.html.')) {
            $this->seen->record($name);
        }

        $design = $this->overrides->design($name, $this->translator->getLocale());

        if (! $design) {
            return null;
        }

        return realpath($design['part'] === 'html' ? self::OVERRIDE : self::OVERRIDE_PLAIN) ?: null;
    }

    /** A view composer for every view; it acts only on Herald's own two. */
    public function compose(View $view): void
    {
        $path = $view->getPath();

        if ($path === realpath(self::BRAND) && ($brand = $this->overrides->brand())) {
            $view->with($this->brandData($brand));
        } elseif ($path === realpath(self::OVERRIDE) || $path === realpath(self::OVERRIDE_PLAIN)) {
            $view->with([
                'heraldRenderer' => $this,
                'heraldView' => $view->name(),
                'heraldDesign' => $this->overrides->design($view->name(), $this->translator->getLocale()),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $data the override view's data
     */
    public function render(array $data, string $part): string
    {
        $name = (string) $data['heraldView'];
        $design = $data['heraldDesign'] ?? null;
        $clean = array_diff_key($data, array_flip(['heraldRenderer', 'heraldView', 'heraldDesign', '__env', 'app']));

        try {
            if (! $design || ! self::wellFormed($design['blocks'] ?? null)) {
                throw new \RuntimeException('The design for '.$name.' is missing or damaged.');
            }

            return $this->design($design['key'], $design['blocks'], $clean, $part);
        } catch (\Throwable $e) {
            $this->log->error('Herald could not render its design for the email '.$name.'; sent the original instead.', ['exception' => $e]);

            return $this->views->file($this->finder?->original($name) ?? '', $clean)->render();
        }
    }

    /**
     * The design as an email part. Used for real sends and for previews (with
     * sample values in $values).
     *
     * @param list<array<string, mixed>> $blocks
     * @param array<string, mixed> $data
     * @param array<string, string>|null $values
     */
    public function design(string $key, array $blocks, array $data, string $part, ?array $values = null): string
    {
        $base = $this->url->to('forum')->base();
        $values ??= $this->variables->values($data, Variables::used($blocks), $key);
        $dir = Brand::rtl($this->translator->getLocale()) ? 'rtl' : 'ltr';

        if ($part === 'html') {
            $body = $this->personaliser->html($this->blocks->html($blocks, [], $this->accent(), $base), $values, Url::URL_TAGS);

            return $this->views->make('ernestdefoe-herald::email.forum', ['heraldBody' => new HtmlString($body), 'heraldDir' => $dir] + $data)->render();
        }

        $text = $this->personaliser->text($this->blocks->text($blocks, [], $base), $values, Url::URL_TAGS);

        return $this->views->make('ernestdefoe-herald::email.forum_plain', ['heraldText' => $text] + $data)->render();
    }

    /** Every block saved through Blocks has these; anything else came from somewhere else. */
    /**
     * The branded layout with its CSS inlined, for clients that drop <style>.
     * Should the inliner ever fail, the email goes out as rendered: it still
     * has its <style>, so only those clients lose the colours.
     */
    public function inline(string $html): string
    {
        try {
            return (new CssToInlineStyles())->convert($html);
        } catch (\Throwable $e) {
            $this->log->error('Herald could not inline the branded email layout; sent it with its <style> only.', ['exception' => $e]);

            return $html;
        }
    }

    private static function wellFormed(mixed $blocks): bool
    {
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            return false;
        }

        foreach ($blocks as $block) {
            if (! is_array($block) || ! is_string($block['id'] ?? null) || ! isset(Blocks::FIELDS[$block['type'] ?? '']) || ! is_array($block['data'] ?? null) || ! is_array($block['style'] ?? null)) {
                return false;
            }

            foreach (array_keys(Blocks::FIELDS[$block['type']]) as $field) {
                if (! array_key_exists($field, $block['data'])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Links and buttons: the brand's colour when branding is on, else the forum's. */
    public function accent(): string
    {
        $brand = $this->overrides->brand();
        $colour = $brand ? $brand['colors']['button'] : (string) $this->settings->get('theme_primary_color');

        return preg_match('/^#[0-9a-f]{6}$/i', $colour) ? strtolower($colour) : '#4d698e';
    }

    /**
     * @param array<string, mixed> $brand
     *
     * @return array<string, mixed>
     */
    public function brandData(array $brand): array
    {
        $locale = $this->translator->getLocale();
        $base = $this->url->to('forum')->base();
        $logo = $brand['logos'][$locale] ?? $brand['logos'][explode('_', $locale)[0]] ?? null;

        // Core's email logo: the one uploaded for email, a copy of the forum
        // logo, or Logo Manager's seasonal logo where it is installed (it
        // replaces EmailLogo with its own).
        $logo = $logo ? ['url' => $logo, 'width' => null, 'height' => null] : $this->logo->resolve();

        $footer = $brand['footer'] !== '' ? $this->markup->html($brand['footer'], 'margin:12px 0 0;font-size:12px;', $brand['colors']['link'], $base) : '';
        $links = [];

        foreach ($brand['social'] as $item) {
            $links[] = '<a href="'.e($this->markup->absolute($item['url'], $base)).'" style="color:'.$brand['colors']['link'].';font-weight:600;text-decoration:none;">'
                .e($this->translator->trans('ernestdefoe-herald.forum.builder.networks.'.$item['network'])).'</a>';
        }

        if ($links) {
            $footer .= '<p style="margin:12px 0 0;font-size:13px;">'.implode(' &nbsp;&middot;&nbsp; ', $links).'</p>';
        }

        return [
            'heraldBrand' => $brand,
            'heraldDir' => Brand::rtl($locale) ? 'rtl' : 'ltr',
            'heraldLogo' => $logo,
            'heraldFooter' => new HtmlString($footer),
            'heraldInline' => $this->inline(...),
        ];
    }

}
