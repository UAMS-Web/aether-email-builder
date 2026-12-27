<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

use Statamic\Sites\Site;

/**
 * Reads a site's language as the tag an HTML `lang` attribute takes.
 *
 * Statamic's `lang` names a translation, and Laravel names a regional one with an
 * underscore (`en_US`), where a language tag has a hyphen (`en-US`).
 */
final class SiteLanguage
{
    /**
     * The language tag of a site, or `en` when there is no site or it names no language.
     *
     * Only the separator is changed: a value that is malformed otherwise is left for
     * {@see EmailCompiler::document()} to refuse.
     *
     * @param  Site|null  $site  The site.
     */
    public static function tag(?Site $site): string
    {
        $lang = $site?->lang();

        return is_string($lang) ? str_replace('_', '-', $lang) : 'en';
    }
}
