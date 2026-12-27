<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use DateTimeImmutable;
use InvalidArgumentException;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;

/**
 * A campaign frozen for sending: the compiled message, its audience, its sender, when to send it and how to track it.
 *
 * Freezing writes one after the preflight gate and approval, so a later edit to the campaign
 * cannot change what is sent. A list send holds the sending service's list identifiers, never a
 * recipient's address; a one-off send holds its recipients instead.
 */
final readonly class SendRecord
{
    /**
     * The record.
     *
     * @param  string  $id  The send record's identifier.
     * @param  string  $title  The campaign's title, for the sending service's own list of campaigns.
     * @param  CompiledCampaign  $message  The compiled subject, preheader, HTML part and plain-text part, with merge placeholders.
     * @param  list<string>  $listIds  The sending service's identifiers of the lists to send to.
     * @param  Sender  $sender  Who the send is from.
     * @param  DateTimeImmutable|null  $sendAt  When to send it, or null to send now.
     * @param  Tracking  $tracking  How opens and clicks are tracked.
     * @param  array<string, string>  $sharedValues  The values of the merge tags that are the same for every recipient, such as `site_name`, by handle.
     * @param  list<Recipient>  $recipients  A one-off send's recipients, which a list send has none of.
     * @param  string  $site  The handle of the site it is sent from, or empty when not known.
     * @param  array{campaign: array<string, mixed>, lists: array<string, array<string, mixed>>}  $fields  The values of the host's own fields the approval covers, by handle: the campaign's, and each list's by its registry entry's identifier.
     *
     * @throws InvalidArgumentException When the identifier is empty, a list identifier is empty, or the send has both lists and recipients or neither.
     */
    public function __construct(
        public string $id,
        public string $title,
        public CompiledCampaign $message,
        public array $listIds,
        public Sender $sender,
        public ?DateTimeImmutable $sendAt = null,
        public Tracking $tracking = Tracking::Aggregate,
        public array $sharedValues = [],
        public array $recipients = [],
        public string $site = '',
        public array $fields = ['campaign' => [], 'lists' => []],
    ) {
        if (trim($id) === '') {
            throw new InvalidArgumentException('A send record needs an identifier.');
        }

        if (($listIds === []) === ($recipients === []) || in_array('', array_map(trim(...), $listIds), true)) {
            throw new InvalidArgumentException("The send record '{$id}' needs lists or recipients, not both, and no empty list identifier.");
        }
    }

    /**
     * The same send to fewer of its recipients.
     *
     * @param  list<Recipient>  $recipients  The recipients left.
     *
     * @throws InvalidArgumentException When none are left.
     */
    public function withRecipients(array $recipients): self
    {
        return new self($this->id, $this->title, $this->message, $this->listIds, $this->sender, $this->sendAt, $this->tracking, $this->sharedValues, $recipients, $this->site, $this->fields);
    }

    /**
     * The same send with no time once its time has come, so the service sends it now.
     *
     * A send still ahead of its time keeps it, for the service to hold.
     */
    public function whenDue(): self
    {
        return $this->sendAt instanceof DateTimeImmutable && $this->sendAt <= now()
            ? new self($this->id, $this->title, $this->message, $this->listIds, $this->sender, null, $this->tracking, $this->sharedValues, $this->recipients, $this->site, $this->fields)
            : $this;
    }

    /**
     * Whether this is a one-off send to its own recipients rather than a send to lists.
     */
    public function isOneOff(): bool
    {
        return $this->recipients !== [];
    }
}
