<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Sending;

use DateTimeImmutable;

/**
 * A decision on a campaign: who approved or rejected it, when, why, and the fingerprint of what they saw.
 */
final readonly class Approval
{
    /**
     * The decision.
     *
     * @param  ApprovalStatus  $status  The decision.
     * @param  string  $userId  The identifier of the user who made it.
     * @param  DateTimeImmutable  $at  When it was made.
     * @param  string  $reason  Why, which a rejection needs.
     * @param  string  $fingerprint  The fingerprint of the campaign as decided on.
     */
    public function __construct(
        public ApprovalStatus $status,
        public string $userId,
        public DateTimeImmutable $at,
        public string $reason,
        public string $fingerprint,
    ) {}

    /**
     * Whether it approves the campaign as it stands now, given its current fingerprint.
     *
     * @param  string  $fingerprint  The campaign's fingerprint now.
     */
    public function approves(string $fingerprint): bool
    {
        return $this->status === ApprovalStatus::Approved && hash_equals($this->fingerprint, $fingerprint);
    }
}
