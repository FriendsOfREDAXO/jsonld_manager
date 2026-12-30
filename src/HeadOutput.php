<?php

namespace FriendsOfRedaxo\JsonLdManager;

use Redaxo\Core\Config;
use Redaxo\Core\Content\Article;

/**
 * Adds the JSON-LD script and the legacy meta tags to the head of a page.
 *
 * @internal
 */
final class HeadOutput
{
    /** Whether the text holds static head markup only, no code. */
    public static function isAllowedLegacyMeta(string $html): bool
    {
        if (preg_match('/<\s*(?:\?|script|iframe|object|embed|applet)|(?:javascript|vbscript):/i', $html)) {
            return false;
        }

        // the text of a well-formed meta tag may contain something like "once = ...", everywhere else it is an event handler
        $attribute = '\s+(?!on)[a-z][a-z0-9:_-]*(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'))?';
        $rest = (string) preg_replace('~<meta(?:' . $attribute . ')*\s*/?>~i', '', $html);

        return !preg_match('~[\s<"\'/]on[a-z]+\s*=~i', $rest);
    }

    public static function add(string $content): string
    {
        $headEnd = stripos($content, '</head>');
        if (false === $headEnd) {
            return $content;
        }

        $article = Article::getCurrent();
        if (!$article || !jsonld_is_template_output_allowed($article)) {
            return $content;
        }

        $head = substr($content, 0, $headEnd);
        $body = substr($content, $headEnd);

        $legacyMeta = trim((string) Config::get('jsonld_manager', 'legacy_meta_raw', ''));
        if ('' !== $legacyMeta) {
            // after the last meta tag of the head, otherwise at its end
            $position = strlen($head);
            if (preg_match_all('/<meta[^>]*>/i', $head, $matches, PREG_OFFSET_CAPTURE) && [] !== $matches[0]) {
                [$tag, $offset] = $matches[0][array_key_last($matches[0])];
                $position = $offset + strlen($tag);
            }
            $head = substr($head, 0, $position) . "\n" . $legacyMeta . "\n" . substr($head, $position);
        }

        return $head . jsonld_render() . $body;
    }
}
