<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Content;

use Statamic\Sites\Site;

/**
 * Where a content set gets what it lists. A host binds its own with {@see ContentSources::register()}.
 */
interface ContentSource
{
    /**
     * Whether the source can be used on this site install; a set without a usable source is not offered to editors.
     */
    public function available(): bool;

    /**
     * The fields an editor chooses the content with, shown in the set beside its heading and limit.
     *
     * @return list<array{handle: string, field: array<string, mixed>}>
     */
    public function fields(): array;

    /**
     * What a set lists, for the site the campaign is sent from.
     *
     * Every item must belong to that site, be published, and be fit for anyone who receives
     * the email or opens its public archive page.
     *
     * @param  array<string, mixed>  $values  The set's saved values, its `limit` among them.
     * @param  Site  $site  The sending site.
     */
    public function select(array $values, Site $site): ContentSelection;
}
