<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Lists;

use Statamic\Entries\Entry;

/**
 * A sending service's list as the registry records it: its identifier there and its metadata, never its members.
 */
final readonly class CampaignList
{
    /**
     * The list.
     *
     * @param  string  $id  The registry entry's identifier.
     * @param  string  $title  The list's name.
     * @param  string  $sendyListId  The list's identifier in Sendy.
     * @param  string  $site  The handle of the site that owns the list.
     * @param  float|null  $lastComplaintRate  The share of the last send's recipients who reported it as spam, in percent, when recorded.
     * @param  bool  $complaintRateReviewed  Whether someone has reviewed that rate and cleared the list to send again.
     * @param  Entry|null  $entry  The registry entry, whose other fields (such as a host's `provenance`) a rule pack reads through `value()`.
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $sendyListId,
        public string $site,
        public ?float $lastComplaintRate,
        public bool $complaintRateReviewed = false,
        public ?Entry $entry = null,
    ) {}

    /**
     * A field of the list's registry entry, such as one a host adds to the list blueprint.
     *
     * @param  string  $field  The field handle.
     * @return mixed The value, or null when the list has no entry or the field is not set.
     */
    public function value(string $field): mixed
    {
        return $this->entry?->value($field);
    }
}
