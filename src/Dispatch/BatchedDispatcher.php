<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

/**
 * A dispatcher that sends a one-off send a batch at a time, each batch by a job of its own.
 *
 * One job that sends every message of a large one-off can be cut off by the queue worker's time
 * limit, so the add-on hands the recipients over in batches small enough to finish well inside it.
 * A batch whose job dies is never sent again, because nobody may be sent the same message twice.
 */
interface BatchedDispatcher extends CampaignDispatcher
{
    /**
     * How many recipients one batch holds.
     */
    public function batchSize(): int;

    /**
     * Refuse the whole send before any batch goes when it cannot be filled for some recipient.
     *
     * @param  SendRecord  $record  The frozen one-off send.
     *
     * @throws DispatchFailed When the send cannot be filled, so nothing is sent.
     */
    public function check(SendRecord $record): void;

    /**
     * Send one batch of the send's recipients.
     *
     * @param  SendRecord  $record  The frozen one-off send, with all its recipients.
     * @param  int  $batch  The batch's position, counting from zero.
     *
     * @throws DispatchFailed When nothing in the batch could be sent, and nobody in it was sent to.
     */
    public function dispatchBatch(SendRecord $record, int $batch): BatchResult;
}
