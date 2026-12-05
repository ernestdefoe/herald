<?php

namespace ErnestDefoe\Herald\Builder;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * The HTML block: email HTML an admin writes by hand, cleaned on save by an
 * allow-list. Only these tags and these attributes survive; links and images
 * go through Url like every other block, so a "javascript:" address or an
 * http image cannot get in. Anything else (script, style, iframe, forms,
 * event handlers, comments) is dropped, keeping the text inside a dropped
 * formatting tag but never the inside of script, style or template.
 */
class Html
{
    private const TAGS = [
        'a', 'b', 'strong', 'i', 'em', 'u', 's', 'small', 'sub', 'sup', 'br', 'hr', 'p', 'div', 'span', 'center',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'code', 'ul', 'ol', 'li',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'img',
    ];

    /** Removed with everything inside them. */
    private const DROP = ['script', 'style', 'template', 'iframe', 'object', 'embed', 'form', 'textarea', 'select', 'noscript', 'svg', 'math', 'head', 'title'];

    private const ATTRIBUTES = [
        'style', 'align', 'valign', 'width', 'height', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'colspan', 'rowspan', 'role', 'title', 'dir',
    ];

    public function __construct(private Url $url)
    {
    }

    public function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="herald-html">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('herald-html');

        if (! $root) {
            return '';
        }

        $this->walk($root);

        $out = '';

        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }

    private function walk(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);

                if (in_array($tag, self::DROP, true)) {
                    $child->parentNode?->removeChild($child);
                    continue;
                }

                $this->walk($child);

                if (! in_array($tag, self::TAGS, true)) {
                    // Unknown formatting: keep what it says, drop the tag.
                    while ($child->firstChild) {
                        $child->parentNode?->insertBefore($child->firstChild, $child);
                    }

                    $child->parentNode?->removeChild($child);
                    continue;
                }

                $this->attributes($child, $tag);
            } elseif ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $child->parentNode?->removeChild($child);
            }
        }
    }

    private function attributes(DOMElement $element, string $tag): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->nodeName);
            $value = $attribute->nodeValue ?? '';

            $keep = match (true) {
                $name === 'href' && $tag === 'a' => ($value = $this->url->link($value)) !== '',
                $name === 'src' && $tag === 'img' => ($value = $this->url->image($value)) !== '',
                $name === 'alt' && $tag === 'img' => true,
                $name === 'style' => ($value = $this->style($value)) !== '',
                default => in_array($name, self::ATTRIBUTES, true),
            };

            $element->removeAttribute($attribute->nodeName);

            if ($keep) {
                $element->setAttribute($name, $value);
            }
        }
    }

    /**
     * Inline CSS, without the parts that load or run anything: no url(),
     * image-set(), cross-fade(), src(), expression(), @import, behaviors or
     * escapes that could spell them.
     */
    private function style(string $css): string
    {
        $css = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $css);

        if (preg_match('/url\s*\(|image-set|cross-fade|src\s*\(|expression|@import|behavior|-moz-binding|javascript:|\\\\/i', $css)) {
            return '';
        }

        return mb_substr(trim($css), 0, 1000);
    }
}
