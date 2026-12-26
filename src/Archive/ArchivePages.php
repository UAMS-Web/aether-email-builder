<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Archive;

use InvalidArgumentException;
use Statamic\Facades\Site as Sites;
use Statamic\Sites\Site;

/**
 * Where a sent campaign's archive page is, from the `archive` config.
 *
 * The address is made of the sending site's address and the campaign's identifier,
 * so it is known before the send and the compiled email can link to it.
 */
final class ArchivePages
{
    /**
     * The path under a site's address when the config sets none.
     */
    private const string PATH = 'email-archive';

    /**
     * Whether sent campaigns are published as pages.
     */
    public static function enabled(): bool
    {
        // A headless install serves no web route, so it has no page to link to
        return config('aether-email-builder.archive.enabled', true) === true && config('statamic.routes.enabled', true) !== false;
    }

    /**
     * The path the pages sit under, without surrounding slashes.
     *
     * @throws InvalidArgumentException When the `aether-email-builder.archive.path` config is not a URL path.
     */
    public static function path(): string
    {
        $path = config('aether-email-builder.archive.path', self::PATH);
        $path = is_string($path) ? trim($path, '/') : '';
        if (preg_match('#\A[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*\z#', $path) !== 1) {
            throw new InvalidArgumentException('The `aether-email-builder.archive.path` config must be a URL path, such as email-archive.');
        }

        return $path;
    }

    /**
     * A campaign's archive address on a site, or null when pages are off or the site has no absolute address.
     *
     * @param  string  $site  The handle of the site the campaign is sent from.
     * @param  string  $campaignId  The campaign's identifier.
     */
    public static function url(string $site, string $campaignId): ?string
    {
        $found = self::enabled() ? Sites::get($site) : null;
        $base = $found instanceof Site ? $found->url() : null;

        // A relative site address takes its host from the app's URL, never from the request,
        // so a queued send and a forged Host header get the same address as the editor
        $app = config('app.url');
        if (is_string($base) && preg_match('#\Ahttps?://#i', $base) !== 1 && is_string($app)) {
            $base = rtrim($app, '/').'/'.ltrim($base, '/');
        }

        if (! is_string($base) || preg_match('#\Ahttps?://#i', $base) !== 1) {
            return null;
        }

        return rtrim($base, '/').'/'.self::path().'/'.rawurlencode($campaignId);
    }
}
