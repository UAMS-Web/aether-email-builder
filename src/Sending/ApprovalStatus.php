<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Sending;

/**
 * Where a campaign stands in its approval.
 */
enum ApprovalStatus: string
{
    /**
     * Waiting for someone other than its author to approve it.
     */
    case Pending = 'pending';

    /**
     * Approved as it stood when approved.
     */
    case Approved = 'approved';

    /**
     * Rejected, with a reason.
     */
    case Rejected = 'rejected';

    /**
     * Approved and then sent, which uses the approval up: another send needs another approval.
     */
    case Sent = 'sent';
}
