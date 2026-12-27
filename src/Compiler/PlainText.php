<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;

/**
 * Writes a campaign's plain-text part from the same blocks its HTML part is compiled from.
 *
 * A link keeps its address beside its text, a button becomes its label and
 * address, and an image becomes its alternative text in brackets, so the text
 * part says everything the HTML part does.
 */
final class PlainText
{
    /**
     * The line a divider becomes.
     */
    private const string DIVIDER = '----------';

    /**
     * The plain-text part of a campaign.
     *
     * @param  list<array<string, mixed>>  $blocks  The blocks, as {@see EmailCompiler::rows()} takes them.
     * @param  BrandValues  $brand  The sending site's brand values.
     * @param  string  $unsubscribe  The unsubscribe link placeholder the sending service fills in.
     * @param  string|null  $webVersion  The address of the email's archive page, or null for none.
     */
    public static function of(array $blocks, BrandValues $brand, string $unsubscribe, ?string $webVersion = null): string
    {
        // The header: the site, and its parent entity
        $parts = $webVersion === null ? [] : ['View this email in your browser: '.$webVersion];
        $parts[] = $brand->parentName === null ? $brand->siteName : $brand->siteName."\n".$brand->parentName;

        // Each block, in order
        $body = self::body($blocks);
        if ($body !== '') {
            $parts[] = $body;
        }

        // The footer: notices, the sender and its address, and the unsubscribe link
        $parts[] = self::DIVIDER;
        array_push($parts, ...$brand->notices);
        $parts[] = implode("\n", [$brand->siteName, ...$brand->postalAddress]);
        $parts[] = 'Unsubscribe: '.$unsubscribe;

        return implode("\n\n", $parts)."\n";
    }

    /**
     * The blocks alone as text, without the header and footer.
     *
     * @param  list<array<string, mixed>>  $blocks  The blocks.
     */
    public static function body(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            $part = self::block($block);
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * One block as text.
     *
     * @param  array<string, mixed>  $block  The block.
     */
    private static function block(array $block): string
    {
        $value = fn (string $key): string => trim(is_scalar($block[$key] ?? null) ? (string) $block[$key] : '');

        return match ($block['type'] ?? null) {
            'text' => self::fromHtml($value('text')),
            'email_heading' => $value('text'),
            'email_text' => (string) preg_replace('/\R\s*\R/', "\n\n", $value('text')),
            'email_button' => $value('label').': '.$value('url'),
            'email_image' => ($block['decorative'] ?? false) === true ? '' : '['.$value('alt').']',
            'email_divider' => self::DIVIDER,
            'email_news', 'email_people', 'email_events' => self::content($block),
            default => '',
        };
    }

    /**
     * A content block as text: its heading, then each item with its address. Empty when it lists nothing.
     *
     * @param  array<string, mixed>  $block  The block, its items filled in.
     */
    private static function content(array $block): string
    {
        $parts = array_map(
            fn (array $item): string => implode("\n", array_filter([$item['title'], $item['meta'], $item['summary'], $item['url']], fn (string $line): bool => $line !== '')),
            ContentSources::items($block),
        );
        $heading = is_string($block['heading'] ?? null) ? trim($block['heading']) : '';

        return $parts === [] ? '' : implode("\n\n", $heading === '' ? $parts : [$heading, ...$parts]);
    }

    /**
     * The editor's rich-text HTML as text, with each link's address after its text.
     *
     * @param  string  $html  The HTML.
     */
    private static function fromHtml(string $html): string
    {
        // Write each link as its text and address
        $html = (string) preg_replace_callback('#<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>#is', function (array $match): string {
            $url = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5);
            $text = trim(html_entity_decode(strip_tags($match[3]), ENT_QUOTES | ENT_HTML5));

            return htmlspecialchars($text === '' || $text === $url ? $url : "{$text} ({$url})", ENT_QUOTES | ENT_HTML5);
        }, $html);

        // Break lines and paragraphs where the HTML does, then drop the tags
        $html = (string) preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = self::markListItems($html);
        $html = (string) preg_replace('#</(p|h[1-6]|li|blockquote|ul|ol)>#i', "\n\n", $html);

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        // Trim each line, and keep no more than one blank line in a row
        $lines = array_map(trim(...), preg_split('/\R/', $text) ?: []);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /**
     * Start each list item with its number in a numbered list, and with a dash in any other.
     *
     * @param  string  $html  The HTML.
     */
    private static function markListItems(string $html): string
    {
        // The open lists, innermost last: the next item's number, or null for a list without numbers
        $lists = [];

        return (string) preg_replace_callback('#<(/?)(ol|ul|li)\b([^>]*)>#i', function (array $match) use (&$lists): string {
            $tag = strtolower($match[2]);
            if ($match[1] !== '') {
                if ($tag !== 'li') {
                    array_pop($lists);
                }

                return $match[0];
            }

            if ($tag !== 'li') {
                $start = preg_match('/\bstart\s*=\s*["\']?(-?\d+)/i', $match[3], $found) === 1 ? (int) $found[1] : 1;
                $lists[] = $tag === 'ol' ? $start : null;

                return $match[0];
            }

            $innermost = array_key_last($lists);
            $number = $innermost === null ? null : $lists[$innermost];
            if ($number === null) {
                return '- ';
            }

            $lists[$innermost] = $number + 1;

            return $number.'. ';
        }, $html);
    }
}
