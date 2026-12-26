<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Lists;

use Statamic\Entries\Collection as EntryCollection;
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
     * Every published list of a site's registry, in the collection's order.
     *
     * @param  string  $site  The site's handle.
     * @return list<CampaignList>
     */
    public function inSite(string $site): array
    {
        $lists = [];
        foreach (Entries::whereCollection(ServiceProvider::listCollection()) as $entry) {
            if ($entry instanceof Entry && $entry->published() && $entry->locale() === $site) {
                $lists[] = self::fromEntry($entry);
            }
        }

        return $lists;
    }

    /**
     * The registry entry identifiers a campaign names, in its order, whether or not each still exists.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string>
     */
    public static function namedBy(Entry $campaign): array
    {
        return self::idsIn($campaign->value(self::CAMPAIGN_FIELD));
    }

    /**
     * The registry entry identifiers a `lists` field value holds, once each, in its order.
     *
     * @param  mixed  $value  The field's value.
     * @return list<string>
     */
    public static function idsIn(mixed $value): array
    {
        $ids = is_array($value) ? $value : (is_string($value) ? [$value] : []);

        return array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_string($id) && $id !== '')));
    }

    /**
     * A complaint rate as a number, so `1` and `1.0` read the same, or null when there is none.
     *
     * @param  mixed  $value  The stored value.
     */
    private static function rate(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * An entry's value of a field as it was loaded, before this save.
     *
     * @param  Entry  $entry  The entry.
     * @param  string  $field  The field handle.
     */
    private static function original(Entry $entry, string $field): mixed
    {
        $original = $entry->getOriginal();

        return is_array($original) ? data_get($original, 'data.'.$field, data_get($original, $field)) : null;
    }

    /**
     * Turn a list's review off when a new complaint rate is entered without it.
     *
     * A review clears one rate; a later rate over the limit needs its own.
     *
     * @param  mixed  $entry  The entry being saved.
     */
    public static function resetReviewOnNewRate(mixed $entry): void
    {
        $collection = $entry instanceof Entry ? $entry->collection() : null;
        if ($entry instanceof Entry && $collection instanceof EntryCollection && $collection->handle() === ServiceProvider::listCollection()
            && self::rate($entry->get('last_complaint_rate')) !== self::rate(self::original($entry, 'last_complaint_rate'))
            && ! $entry->isDirty('complaint_rate_reviewed')) {
            $entry->set('complaint_rate_reviewed', false);
        }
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
            $entry->value('complaint_rate_reviewed') === true,
            $entry,
        );
    }
}
