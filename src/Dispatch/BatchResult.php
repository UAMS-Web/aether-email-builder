<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

/**
 * What one batch of a one-off send came to.
 *
 * A batch that ran to its end has no `unsent` recipients and no `stopped` text. One the mailer
 * stopped partway reports how many messages went and the recipients from the one in flight
 * onward, who may or may not have been sent to.
 */
final readonly class BatchResult
{
    /**
     * The result.
     *
     * @param  int  $sent  How many messages the mailer took.
     * @param  int  $rejected  How many recipients the mail server refused one by one, such as a mailbox that does not exist.
     * @param  int  $suppressed  How many recipients were dropped before sending because they opted out, bounced or complained.
     * @param  list<Recipient>  $unsent  The recipients the batch did not finish: the one in flight and those after it.
     * @param  string  $stopped  Why the batch stopped, without any address, or nothing when it ran to its end.
     */
    public function __construct(
        public int $sent,
        public int $rejected = 0,
        public int $suppressed = 0,
        public array $unsent = [],
        public string $stopped = '',
    ) {}

    /**
     * Whether the batch ran to its end.
     */
    public function finished(): bool
    {
        return $this->stopped === '';
    }
}
