<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

/**
 * Hands a frozen send record to a sending service.
 *
 * The add-on calls a dispatcher only after the preflight gate, approval and freezing, so a
 * dispatcher never reads the campaign entry, never compiles anything and stores no recipient
 * address. The contract is the wiki's Dispatchers page.
 */
interface CampaignDispatcher
{
    /**
     * The sending service's name, as a result and a failure name it.
     */
    public function service(): string;

    /**
     * Hand a send record to the service, unchanged but for the merge tags and the unsubscribe link.
     *
     * @param  SendRecord  $record  The frozen send.
     *
     * @throws DispatchFailed When the service refuses the send, or may have taken it without confirming.
     */
    public function dispatch(SendRecord $record): DispatchResult;
}
