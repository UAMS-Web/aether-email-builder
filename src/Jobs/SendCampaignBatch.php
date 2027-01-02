<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;
use UAMSWeb\Aether\EmailBuilder\Dispatch\BatchedDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Batching;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchFailed;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Recipient;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Sending\StoppedSendNotice;

/**
 * Sends one batch of a one-off send, then queues the next, or gives the send its outcome after the last.
 *
 * A batch is marked before its first message goes out and is never sent again: a batch found
 * marked but unfinished, whether its job died or ran twice, is recorded as `uncertain` with every
 * recipient in it who may have been missed, and the batches after it still go out. Nobody is
 * mailed the same message twice, and the record says who may not have had it.
 */
#[Tries(1)]
final class SendCampaignBatch implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * The job.
     *
     * @param  string  $sendId  The frozen send's identifier.
     * @param  int  $batch  The batch's position, counting from zero.
     */
    public function __construct(public readonly string $sendId, public readonly int $batch) {}

    /**
     * Send the batch, record how it ended, and go on to the next.
     *
     * @param  SendStore  $store  Where the send is kept.
     * @param  CampaignDispatcher  $dispatcher  The configured dispatcher.
     */
    public function handle(SendStore $store, CampaignDispatcher $dispatcher): void
    {
        // Hold the send while its batch goes, so two runs of this job cannot both send it
        $lock = Cache::lock(DispatchCampaignSend::lockName($this->sendId), 600);
        try {
            $lock->block(DispatchCampaignSend::CANCEL_SECONDS + 5);
        } catch (LockTimeoutException) {
            Log::warning('A campaign batch was not sent: another run holds the send.', ['send_record' => $this->sendId, 'batch' => $this->batch]);

            return;
        }

        try {
            $ended = $this->sendOnce($store, $dispatcher);
        } finally {
            $lock->release();
        }

        if ($ended) {
            self::proceed($store, $this->sendId, $this->batch);
        }
    }

    /**
     * Record a batch whose job failed as one that may have been sent, and go on to the next.
     *
     * The job is never tried again, so the batch is not sent a second time.
     *
     * @param  Throwable  $exception  Why it failed.
     */
    public function failed(Throwable $exception): void
    {
        $store = app(SendStore::class);
        if (($store->outcome($this->sendId)['state'] ?? null) !== 'dispatching') {
            return;
        }

        $record = $store->record($this->sendId);
        $batches = $store->batches($this->sendId);
        if (! $record instanceof SendRecord || $batches === null) {
            return;
        }

        // A batch that never began was sent to nobody; one that began may have been sent to
        $began = isset($batches['items'][$this->batch]);
        $ended = $store->endBatch(
            $this->sendId,
            $this->batch,
            $began ? 'uncertain' : 'refused',
            0,
            0,
            0,
            self::slice($record, $batches['size'], $this->batch),
            $began ? "the batch's job failed after it began: ".$exception::class : "the batch's job failed before it began: ".$exception::class,
        );

        Log::error('A campaign batch failed.', ['send_record' => $this->sendId, 'batch' => $this->batch, 'exception' => $exception]);

        if ($ended) {
            self::proceed($store, $this->sendId, $this->batch);
        }
    }

    /**
     * Queue the batch after one that has ended, or give the send its outcome when that was the last.
     *
     * @param  SendStore  $store  Where the send is kept.
     * @param  string  $sendId  The send's identifier.
     * @param  int  $batch  The batch that has just ended.
     */
    public static function proceed(SendStore $store, string $sendId, int $batch): void
    {
        $batches = $store->batches($sendId);
        if ($batches === null) {
            return;
        }

        if ($batch + 1 < $batches['count']) {
            try {
                dispatch(new self($sendId, $batch + 1));

                return;
            } catch (Throwable $throwable) {
                // A queue that refuses the next batch leaves those after this one unsent, so they end as such
                $record = $store->record($sendId);
                for ($left = $batch + 1; $record instanceof SendRecord && $left < $batches['count']; $left++) {
                    $store->endBatch($sendId, $left, 'refused', 0, 0, 0, self::slice($record, $batches['size'], $left), 'the queue refused the batch: '.$throwable::class);
                }

                Log::error('The queue refused a campaign batch.', ['send_record' => $sendId, 'batch' => $batch + 1, 'exception' => $throwable]);
            }
        }

        self::finish($store, $sendId);
    }

    /**
     * Give a send its outcome from its batches, tell whoever made it when it may have gone out unconfirmed, and remove its addresses.
     *
     * @param  SendStore  $store  Where the send is kept.
     * @param  string  $sendId  The send's identifier.
     */
    private static function finish(SendStore $store, string $sendId): void
    {
        $service = app(CampaignDispatcher::class)->service();
        $state = $store->finishBatches($sendId, $service);

        // Tell first: were the purge to fail, nothing runs this again to tell anyone
        if ($state === 'uncertain') {
            app(StoppedSendNotice::class)->uncertain($sendId, $service);
        } elseif ($state === 'refused') {
            app(StoppedSendNotice::class)->stopped($sendId, [__(':service sent nothing: the mail server refused the recipients, or they had opted out.', ['service' => $service])]);
        }

        // The send has an outcome, so its addresses are no longer needed
        $store->purgeRecipients($sendId);
    }

    /**
     * Send the batch unless it has been begun before.
     *
     * @param  SendStore  $store  Where the send is kept.
     * @param  CampaignDispatcher  $dispatcher  The configured dispatcher.
     * @return bool Whether this run ended the batch, and so goes on to the next.
     */
    private function sendOnce(SendStore $store, CampaignDispatcher $dispatcher): bool
    {
        $record = $store->record($this->sendId);
        $batches = $store->batches($this->sendId);
        $batcher = $record instanceof SendRecord ? Batching::for($dispatcher, $record) : null;
        if (($store->outcome($this->sendId)['state'] ?? null) !== 'dispatching' || ! $record instanceof SendRecord || $batches === null || ! $batcher instanceof BatchedDispatcher) {
            Log::warning('A campaign batch was not sent: the send is missing, has an outcome or is not sent in batches.', ['send_record' => $this->sendId, 'batch' => $this->batch]);

            return false;
        }

        $missed = self::slice($record, $batches['size'], $this->batch);

        // A batch begun before is never sent again: its run died, so it may have gone in part
        if (! $store->beginBatch($this->sendId, $this->batch)) {
            return $store->endBatch($this->sendId, $this->batch, 'uncertain', 0, 0, 0, $missed, 'the batch was begun before and is not sent again, so it may have gone in part.');
        }

        try {
            $result = $batcher->dispatchBatch($record, $this->batch);
        } catch (DispatchFailed $dispatchFailed) {
            Log::error('A campaign batch was refused.', ['send_record' => $this->sendId, 'batch' => $this->batch, 'service' => $dispatchFailed->service]);

            return $store->endBatch($this->sendId, $this->batch, 'refused', 0, 0, 0, $missed, $dispatchFailed->answer);
        }

        if ($result->finished()) {
            return $store->endBatch($this->sendId, $this->batch, 'done', $result->sent, $result->rejected, $result->suppressed, [], '');
        }

        Log::error('A campaign batch was stopped partway.', ['send_record' => $this->sendId, 'batch' => $this->batch, 'sent' => $result->sent]);

        return $store->endBatch($this->sendId, $this->batch, 'uncertain', $result->sent, $result->rejected, $result->suppressed, $result->unsent, 'the mailer stopped partway and the message in flight may have gone: '.$result->stopped);
    }

    /**
     * The recipients of one batch.
     *
     * @param  SendRecord  $record  The send.
     * @param  int  $size  How many recipients a batch holds.
     * @param  int  $batch  The batch's position, counting from zero.
     * @return list<Recipient>
     */
    private static function slice(SendRecord $record, int $size, int $batch): array
    {
        return array_slice($record->recipients, $batch * $size, $size);
    }
}
