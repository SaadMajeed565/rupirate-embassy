<?php

declare(strict_types=1);

namespace Rupirate\Negotiate\Core;

/**
 * Default escaping for interpolated data values: a value must never spoof
 * UI structure (heading, form, link, table) in either agent output.
 */
final class Escaper
{
    private function __construct()
    {
    }

    /**
     * Python html.escape(text, quote=True): & < > " ' become
     * &amp; &lt; &gt; &quot; &#x27; (note: &#x27;, not PHP's &#039;).
     */
    public static function html(string $text): string
    {
        return str_replace(
            ['&', '<', '>', '"', "'"],
            ['&amp;', '&lt;', '&gt;', '&quot;', '&#x27;'],
            $text,
        );
    }

    /** Python html.unescape(). */
    public static function unescapeHtml(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Reference _escape_value(): newlines flattened, HTML entities, then
     * markdown link/code/table characters backslash-escaped.
     */
    public static function escapeValue(string $text): string
    {
        $text = str_replace(["\r\n", "\n", "\r"], ' ', $text);
        $text = self::html($text);
        foreach (['\\', '`', '[', ']', '|'] as $ch) {
            $text = str_replace($ch, '\\' . $ch, $text);
        }

        return $text;
    }

    public static function safeUrl(mixed $url): string
    {
        return SafeUrl::sanitize($url);
    }
}
