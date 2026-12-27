<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Links;

use RuntimeException;
use UAMSWeb\Aether\EmailBuilder\Compiler\BlockNumber;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;

/**
 * Makes every link in a campaign's blocks absolute, and adds the campaign's UTM parameters.
 *
 * It runs over the blocks before the HTML and plain-text parts are written, so both carry the
 * same addresses. A relative link, and an entry link, which Bard writes as the entry's path, is
 * resolved against the site. Each web link gets the UTM parameters it does not already carry,
 * unless it is a button whose `track` toggle is off. An empty link, an anchor, a sending-service
 * placeholder such as `[unsubscribe]` and a mailto or tel link are left as they are.
 */
final class LinkPass
{
    /**
     * An `href` attribute of a link in rich text: the part before the value, its quote, and the value.
     */
    private const string HREF = '/(<a\b[^>]*?\shref\s*=\s*)(["\'])(.*?)\2/is';

    /**
     * A link in rich text: its address and its text.
     */
    private const string ANCHOR = '#<a\b[^>]*?\shref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>#is';

    /**
     * Resolve and tag every link in the blocks.
     *
     * @param  list<array<string, mixed>>  $blocks  The blocks, as the compiler reads them.
     * @param  LinkSettings  $settings  The site's address and the campaign's UTM values.
     * @return list<array<string, mixed>> The blocks with their links rewritten.
     */
    public static function apply(array $blocks, LinkSettings $settings): array
    {
        foreach ($blocks as $index => $block) {
            // Rich text: rewrite the address of each link, as an attribute value
            $type = $block['type'] ?? null;
            if ($type === 'text' && is_string($block['text'] ?? null)) {
                $block['text'] = preg_replace_callback(
                    self::HREF,
                    fn (array $match): string => $match[1].$match[2].e(self::url(html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5), $settings)).$match[2],
                    $block['text'],
                ) ?? throw new RuntimeException('The links in block '.BlockNumber::of($index).' could not be read: '.preg_last_error_msg().'.');
            }

            // A button: rewrite its address, tagging it unless the block opts out
            if ($type === 'email_button' && is_string($block['url'] ?? null)) {
                $block['url'] = self::url($block['url'], $settings, ($block['track'] ?? true) !== false);
            }

            // What a content block lists: tag each item's address
            if (in_array($type, ContentSources::SETS, true) && is_array($block['items'] ?? null)) {
                $block['items'] = array_map(fn (array $item): array => [...$item, 'url' => self::url($item['url'], $settings)], ContentSources::items($block));
            }

            $blocks[$index] = $block;
        }

        return $blocks;
    }

    /**
     * Every link in the blocks, with the block it is in and the text a reader sees.
     *
     * @param  list<array<string, mixed>>  $blocks  The blocks.
     * @return list<array{block: int, kind: string, url: string, text: string}>
     */
    public static function links(array $blocks): array
    {
        $links = [];
        foreach ($blocks as $index => $block) {
            $type = $block['type'] ?? null;
            if ($type === 'text' && is_string($block['text'] ?? null)) {
                preg_match_all(self::ANCHOR, $block['text'], $matches, PREG_SET_ORDER);
                foreach ($matches as $match) {
                    $links[] = [
                        'block' => $index,
                        'kind' => 'rich text',
                        'url' => html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5),
                        'text' => trim(html_entity_decode(strip_tags($match[3]), ENT_QUOTES | ENT_HTML5)),
                    ];
                }
            }

            if (in_array($type, ContentSources::SETS, true)) {
                foreach (ContentSources::items($block) as $item) {
                    $links[] = ['block' => $index, 'kind' => 'content item', 'url' => $item['url'], 'text' => $item['title']];
                }
            }

            if ($type === 'email_button') {
                $links[] = [
                    'block' => $index,
                    'kind' => 'button',
                    'url' => is_scalar($block['url'] ?? null) ? (string) $block['url'] : '',
                    'text' => is_scalar($block['label'] ?? null) ? trim((string) $block['label']) : '',
                ];
            }
        }

        return $links;
    }

    /**
     * Resolve one address against the site, and tag it when it is a web link.
     *
     * @param  string  $url  The address as written.
     * @param  LinkSettings  $settings  The site's address and the campaign's UTM values.
     * @param  bool  $track  Whether to add the UTM parameters.
     */
    public static function url(string $url, LinkSettings $settings, bool $track = true): string
    {
        // Leave an empty link, an anchor and a sending-service placeholder for the preflight rules
        $resolved = trim($url);
        if ($resolved === '' || str_starts_with($resolved, '#') || str_starts_with($resolved, '[') || in_array($resolved, $settings->placeholders, true)) {
            return $url;
        }

        // Leave an address that lost its scheme, such as `www.example.org/page` or an email address, for the rules to block
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $resolved) !== 1 && preg_match('#\A(?:[^/?\#]*@|[^/?\#]+\.[a-z]{2,}(?:[/?\#:]|\z))#i', $resolved) === 1) {
            return $url;
        }

        // Resolve a scheme-relative or relative link against the site
        if (str_starts_with($resolved, '//')) {
            $resolved = 'https:'.$resolved;
        } elseif (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $resolved) !== 1) {
            if ($settings->base === null) {
                return $url;
            }

            $resolved = str_starts_with($resolved, '/')
                ? self::origin($settings->base).$resolved
                : rtrim($settings->base, '/').'/'.preg_replace('#\A(\./)+#', '', $resolved);
        }

        if (! $track || $settings->utm === [] || preg_match('#\Ahttps?://#i', $resolved) !== 1) {
            return $resolved;
        }

        return self::tag($resolved, $settings->utm);
    }

    /**
     * The scheme and host of an absolute address, without its path.
     *
     * @param  string  $base  The address.
     */
    private static function origin(string $base): string
    {
        return preg_match('#\Ahttps?://[^/?\#]+#i', $base, $match) === 1 ? $match[0] : rtrim($base, '/');
    }

    /**
     * Add each UTM parameter the address does not already carry, before its fragment.
     *
     * @param  string  $url  An absolute web address.
     * @param  array<string, string>  $utm  The UTM parameters.
     */
    private static function tag(string $url, array $utm): string
    {
        // Split off the fragment and the query
        $fragment = '';
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }

        $query = '';
        $mark = strpos($url, '?');
        if ($mark !== false) {
            $query = substr($url, $mark + 1);
            $url = substr($url, 0, $mark);
        }

        // Keep a UTM value the author wrote, and add the rest
        $add = array_filter($utm, fn (string $key): bool => preg_match('/(?:\A|&)'.preg_quote($key, '/').'=/', $query) !== 1, ARRAY_FILTER_USE_KEY);
        if ($add !== []) {
            $query = ($query === '' ? '' : rtrim($query, '&').'&').http_build_query($add, '', '&', PHP_QUERY_RFC3986);
        }

        return $url.($query === '' ? '' : '?'.$query).$fragment;
    }
}
