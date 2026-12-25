<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use RuntimeException;
use Throwable;

/**
 * A sending service did not take a send, or may have taken it without confirming.
 *
 * The message names the service, the send record and the service's own answer, never a
 * recipient's address.
 */
final class DispatchFailed extends RuntimeException
{
    /**
     * The failure.
     *
     * @param  string  $service  The sending service's name.
     * @param  string  $recordId  The send record's identifier.
     * @param  string  $answer  What the service said, or why it could not be asked.
     * @param  bool  $uncertain  Whether the service may have taken the send, so the person checks it before trying again.
     * @param  Throwable|null  $previous  The exception that caused it.
     */
    public function __construct(
        public readonly string $service,
        public readonly string $recordId,
        public readonly string $answer,
        public readonly bool $uncertain,
        ?Throwable $previous = null,
    ) {
        $outcome = $uncertain
            ? 'may have taken it without confirming; check the service before trying again'
            : 'refused it, and nothing was sent';

        parent::__construct("{$service} {$outcome} (send record '{$recordId}'): {$answer}", 0, $previous);
    }

    /**
     * The service refused the send, so nothing went out and it can be fixed and tried again.
     *
     * @param  string  $service  The sending service's name.
     * @param  string  $recordId  The send record's identifier.
     * @param  string  $answer  What the service said.
     */
    public static function refused(string $service, string $recordId, string $answer): self
    {
        return new self($service, $recordId, $answer, false);
    }

    /**
     * The service may have taken the send without confirming it.
     *
     * @param  string  $service  The sending service's name.
     * @param  string  $recordId  The send record's identifier.
     * @param  string  $answer  What the service said, or why it could not be asked.
     * @param  Throwable|null  $previous  The exception that caused it.
     */
    public static function uncertain(string $service, string $recordId, string $answer, ?Throwable $previous = null): self
    {
        return new self($service, $recordId, $answer, true, $previous);
    }
}
