<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Content;

use Statamic\Sites\Site;

/**
 * A content source that can say, when a scheduled send is due, whether what it listed may still be listed.
 *
 * It is optional. A send freezes what its content sets listed, and nothing checks the items of
 * a source without it again, so something unpublished while a send waits still goes out.
 */
interface ChecksListedContent extends ContentSource
{
    /**
     * Whether one item the source listed is still published and fit for anyone who receives the email.
     *
     * Answer for the item alone. Whether the set would list it today, or something newer took
     * its place, does not matter: the email goes out as it was approved.
     *
     * @param  string  $id  The item's {@see ContentItem::$id}, as the source gave it.
     * @param  Site  $site  The sending site.
     */
    public function mayStillList(string $id, Site $site): bool;
}
