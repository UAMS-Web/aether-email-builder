<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

/**
 * What a sending service reported after taking a send.
 */
enum DispatchState: string
{
    /**
     * The service is sending it now.
     */
    case Sent = 'sent';

    /**
     * The service will send it at the record's scheduled time.
     */
    case Scheduled = 'scheduled';

    /**
     * The service took it and will send it when its own queue reaches it.
     */
    case Queued = 'queued';
}
