<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Strict HTML sanitizer implementing the exact Section 5.3 allowlist.
 */
final class HtmlSanitizer
{
    /** @var string[] */
    private const ALLOWED_TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u',
        'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'blockquote',
        'a', 'img',
    ];

    public static function sanitize(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>';
        $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body instanceof DOMElement) {
            return '';
        }

        self::cleanChildren($body);

        $output = '';
        foreach ($body->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }
        return trim($output);
    }

    private static function cleanChildren(DOMNode $parent): void
    {
        $nodes = [];
        foreach ($parent->childNodes as $child) {
            $nodes[] = $child;
        }

        foreach ($nodes as $node) {
            if ($node->nodeType === XML_COMMENT_NODE) {
                $parent->removeChild($node);
                continue;
            }
            if ($node->nodeType !== XML_ELEMENT_NODE || !$node instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($node->tagName);

            // Drop script/style/iframe/svg contents completely
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'noscript'], true)) {
                $parent->removeChild($node);
                continue;
            }

            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                // Unwrap disallowed container tags while keeping sanitized inner text/allowed tags
                self::cleanChildren($node);
                while ($node->firstChild !== null) {
                    $parent->insertBefore($node->firstChild, $node);
                }
                $parent->removeChild($node);
                continue;
            }

            // Strip all attributes except allowlisted ones per tag
            $keptAttrs = [];
            if ($tag === 'a') {
                $href = trim($node->getAttribute('href'));
                $title = trim($node->getAttribute('title'));
                if ($href !== '' && self::isSafeHref($href)) {
                    $keptAttrs['href'] = $href;
                    if (self::isExternalHref($href)) {
                        $keptAttrs['rel'] = 'noopener nofollow';
                    }
                }
                if ($title !== '') {
                    $keptAttrs['title'] = mb_substr($title, 0, 200);
                }
            } elseif ($tag === 'img') {
                $src = trim($node->getAttribute('src'));
                $alt = trim($node->getAttribute('alt'));
                if ($src !== '' && self::isSafeImageSrc($src)) {
                    $keptAttrs['src'] = $src;
                    $keptAttrs['alt'] = mb_substr($alt, 0, 200);
                } else {
                    $parent->removeChild($node);
                    continue;
                }
            }

            // Remove every attribute first (eliminates on*, style, class, data-*, etc.)
            while ($node->attributes->length > 0) {
                $attr = $node->attributes->item(0);
                if ($attr !== null) {
                    $node->removeAttributeNode($attr);
                }
            }
            foreach ($keptAttrs as $name => $value) {
                $node->setAttribute($name, $value);
            }

            if ($tag !== 'br' && $tag !== 'img') {
                self::cleanChildren($node);
            }
        }
    }

    private static function isSafeHref(string $href): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $href)) {
            return false;
        }
        $lower = strtolower($href);
        if (str_starts_with($lower, 'javascript:') || str_starts_with($lower, 'vbscript:') || str_starts_with($lower, 'data:')) {
            return false;
        }
        if (str_starts_with($lower, 'http://') || str_starts_with($lower, 'https://') || str_starts_with($lower, 'mailto:') || str_starts_with($lower, 'tel:')) {
            return true;
        }
        // Relative paths only (disallow protocol-relative //)
        if (str_starts_with($href, '//')) {
            return false;
        }
        return !preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $href);
    }

    private static function isExternalHref(string $href): bool
    {
        $lower = strtolower($href);
        return str_starts_with($lower, 'http://') || str_starts_with($lower, 'https://');
    }

    private static function isSafeImageSrc(string $src): bool
    {
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $src) || str_contains($src, '..')) {
            return false;
        }
        $lower = strtolower($src);
        if (str_starts_with($lower, 'javascript:') || str_starts_with($lower, 'data:') || str_starts_with($lower, '//') || str_contains($lower, '://')) {
            return false;
        }
        // Must come exclusively from our own uploads/images/
        return (bool) preg_match('#^(?:/[^/]+)*/?uploads/images/(?:products|categories|blog|slides)/[A-Za-z0-9._-]+\.(?:jpg|jpeg|png|webp)$#i', $src);
    }
}
