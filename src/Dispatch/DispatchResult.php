<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

/**
 * What a sending service reported when it took a send.
 */
final readonly class DispatchResult
{
    /**
     * The result.
     *
     * @param  string  $service  The sending service's name.
     * @param  string  $reference  The service's reference for the send, by which a person finds it there.
     * @param  DispatchState  $state  What the service reported.
     * @param  int|null  $recipients  The number of recipients, when the service reports it.
     */
    public function __construct(
        public string $service,
        public string $reference,
        public DispatchState $state,
        public ?int $recipients = null,
    ) {}
}
