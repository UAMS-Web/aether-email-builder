<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Lists;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * Reads the list registry: the entries of the list collection, each one sending service list.
 *
 * The registry holds a list's identifier and metadata only. Its members stay in the sending
 * service, so no subscriber address is stored here.
 */
final class CampaignLists
{
    /**
     * The handle of the field on a campaign that names its lists.
     */
    public const string CAMPAIGN_FIELD = 'lists';

    /**
     * The list a registry entry records, or null when there is no such published entry in the list collection.
     *
     * @param  string  $id  The registry entry's identifier.
     */
    public function find(string $id): ?CampaignList
    {
        $entry = Entries::find($id);

        return $entry instanceof Entry && $entry->collectionHandle() === ServiceProvider::listCollection() && $entry->published()
            ? self::fromEntry($entry)
            : null;
    }

    /**
     * The registry entry identifiers a campaign names, in its order, whether or not each still exists.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string>
     */
    public static function namedBy(Entry $campaign): array
    {
        $ids = $campaign->value(self::CAMPAIGN_FIELD);
        $ids = is_array($ids) ? $ids : (is_string($ids) ? [$ids] : []);

        return array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_string($id) && $id !== '')));
    }

    /**
     * The list a registry entry records.
     *
     * @param  Entry  $entry  The registry entry.
     */
    private static function fromEntry(Entry $entry): CampaignList
    {
        $title = $entry->value('title');
        $sendyId = $entry->value('sendy_list_id');
        $rate = $entry->value('last_complaint_rate');
        $id = $entry->id();
        $site = $entry->locale();

        return new CampaignList(
            is_string($id) ? $id : '',
            is_string($title) ? $title : '',
            is_string($sendyId) ? trim($sendyId) : '',
            is_string($site) ? $site : '',
            is_numeric($rate) ? (float) $rate : null,
        );
    }
}
