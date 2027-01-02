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
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Sending\StoppedSendNotice;

/**
 * Hands one frozen send to the dispatcher, once, unless preflight blocks it by then.
 *
 * A one-off send through a batching dispatcher is handed over a batch at a time instead: this job
 * checks it, starts its batches and queues the first, and `SendCampaignBatch` does the rest.
 *
 * It runs once and is never retried: a dispatch the service may have taken without confirming
 * must be checked in the service by a person, not tried again, or the campaign could go out twice.
 * A send whose outcome is already recorded is left alone for the same reason. Once a one-off send
 * has an outcome, its addresses are reduced to their count and hash. Whoever scheduled a send is
 * emailed when it is stopped before anyone could receive it, or when it may have gone out unconfirmed.
 */
#[Tries(1)]
final class DispatchCampaignSend implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * The longest a cancellation holds a send, in seconds, which its job waits out.
     *
     * The wait stays under the 60 seconds a queue worker gives a job by default.
     */
    public const int CANCEL_SECONDS = 30;

    /**
     * The job.
     *
     * @param  string  $sendId  The frozen send's identifier.
     */
    public function __construct(public readonly string $sendId) {}

    /**
     * The name of the lock that whoever dispatches or cancels a send holds.
     *
     * @param  string  $sendId  The send's identifier.
     */
    public static function lockName(string $sendId): string
    {
        return 'aether-email-builder:send:'.$sendId;
    }

    /**
     * Dispatch the send and record what the service answered.
     *
     * @param  SendStore  $store  Where the send is kept.
     * @param  CampaignDispatcher  $dispatcher  The service's dispatcher.
     * @param  CampaignSending  $sending  Checks the send again before it goes.
     */
    public function handle(SendStore $store, CampaignDispatcher $dispatcher, CampaignSending $sending): void
    {
        // Hold the send while reading and marking it, so two runs of this job cannot both dispatch it.
        // Someone canceling it holds it briefly, so wait that out: a job that gives up is not run again
        $lock = Cache::lock(self::lockName($this->sendId), 600);
        try {
            $lock->block(self::CANCEL_SECONDS + 5);
        } catch (LockTimeoutException) {
            Log::warning('A campaign send was not dispatched: another run holds it.', ['send_record' => $this->sendId]);

            return;
        }

        try {
            $batched = $this->dispatchOnce($store, $dispatcher, $sending);
        } finally {
            $lock->release();
        }

        // Queued once the send is released, since a queue that runs a job as it is queued runs the batch's own wait for it
        if ($batched) {
            dispatch(new SendCampaignBatch($this->sendId, 0));
        }
    }

    /**
     * Record on the send why its job failed, when the failure was not the dispatcher's own.
     *
     * @param  Throwable  $exception  Why it failed.
     */
    public function failed(Throwable $exception): void
    {
        $store = app(SendStore::class);
        $state = $store->outcome($this->sendId)['state'] ?? null;

        // Once a batch has begun the batch jobs own the send, and this job's late failure changes nothing
        if ($state === 'dispatching' && ($store->batches($this->sendId)['items'] ?? []) !== []) {
            return;
        }

        // Tell first, since recording it below can fail too and nothing runs this again
        if ($state === 'frozen') {
            app(StoppedSendNotice::class)->stopped($this->sendId, [__("The send could not be checked or handed over because of an error. The site's log says what it was.")]);
        } elseif ($state === 'dispatching') {
            app(StoppedSendNotice::class)->uncertain($this->sendId);
        }

        if ($state === 'frozen' || $state === 'dispatching') {
            $store->jobFailed($this->sendId, $exception);
        }

        if ($state !== null) {
            // A send that was never handed over went to nobody, so the campaign keeps its addresses
            $store->purgeRecipients($this->sendId, keepPasted: $state === 'frozen');
        }
    }

    /**
     * Dispatch the send if nothing has yet, marking it first so a run that dies midway reads as uncertain.
     *
     * @param  SendStore  $store  Where the send is kept.
     * @param  CampaignDispatcher  $dispatcher  The service's dispatcher.
     * @param  CampaignSending  $sending  Checks the send again before it goes.
     */
    private function dispatchOnce(SendStore $store, CampaignDispatcher $dispatcher, CampaignSending $sending): bool
    {
        $outcome = $store->outcome($this->sendId);
        $record = $store->record($this->sendId);
        if (! $record instanceof SendRecord || ($outcome['state'] ?? null) !== 'frozen') {
            Log::warning('A campaign send was not dispatched: it is missing or already has an outcome.', ['send_record' => $this->sendId, 'state' => $outcome['state'] ?? null]);

            return false;
        }

        // Check it again: a list, a rule or a setting may have changed since it was approved. The
        // campaign keeps its pasted addresses, since nothing went to them
        $blockers = $sending->dueBlockers($this->sendId, $record);
        if ($blockers !== []) {
            $store->blocked($this->sendId, $blockers);
            // Before the purge: were that to fail, this job would not run again to tell anyone
            app(StoppedSendNotice::class)->stopped($this->sendId, array_map(static fn (Finding $finding): string => $finding->message, $blockers));
            $store->purgeRecipients($this->sendId, keepPasted: true);
            Log::error('A campaign send was not dispatched: preflight blocked it when it was due.', ['send_record' => $this->sendId, 'rules' => array_map(static fn (Finding $finding): string => $finding->rule, $blockers)]);

            return false;
        }

        $store->dispatching($this->sendId);

        try {
            // A one-off goes out a batch at a time, each batch by a job of its own, so no job runs past the queue's time limit
            $batcher = Batching::for($dispatcher, $record);
            if ($batcher instanceof BatchedDispatcher) {
                $batcher->check($record->whenDue());
                $store->startBatches($this->sendId, (int) ceil(count($record->recipients) / $batcher->batchSize()), $batcher->batchSize());

                return true;
            }

            $store->dispatched($this->sendId, $dispatcher->dispatch($record->whenDue()));
        } catch (DispatchFailed $dispatchFailed) {
            $store->failed($this->sendId, $dispatchFailed);
            // One the service may have taken is not called stopped: a person must look in the service
            if ($dispatchFailed->uncertain) {
                app(StoppedSendNotice::class)->uncertain($this->sendId, $dispatchFailed->service);
            } else {
                app(StoppedSendNotice::class)->stopped($this->sendId, [__(':service refused it: :answer', ['service' => $dispatchFailed->service, 'answer' => $dispatchFailed->answer])]);
            }

            Log::error('A campaign send failed.', ['send_record' => $this->sendId, 'service' => $dispatchFailed->service, 'uncertain' => $dispatchFailed->uncertain, 'exception' => $dispatchFailed]);
        }

        // The send has an outcome, so its addresses are no longer needed
        $store->purgeRecipients($this->sendId);

        return false;
    }
}
