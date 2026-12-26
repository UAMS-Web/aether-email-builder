<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use Psr\Log\LoggerInterface;

/**
 * Writes each send to the log instead of handing it to a service, for tests and for a site with no sending service yet.
 *
 * It logs the record's identifier, title, list count, schedule and tracking, never the message
 * or an address, and keeps the records it was given for a test to read.
 */
final class LogDispatcher implements CampaignDispatcher
{
    /**
     * The records dispatched so far, oldest first.
     *
     * @var list<SendRecord>
     */
    private array $dispatched = [];

    /**
     * The dispatcher.
     *
     * @param  LoggerInterface  $logger  Where each send is written.
     */
    public function __construct(private readonly LoggerInterface $logger) {}

    #[\Override]
    public function service(): string
    {
        return 'Log';
    }

    #[\Override]
    public function dispatch(SendRecord $record): DispatchResult
    {
        // Record the send, and log what identifies it
        $this->dispatched[] = $record;
        $this->logger->info('Email Builder logged a campaign send instead of sending it.', [
            'send_record' => $record->id,
            'title' => $record->title,
            'lists' => count($record->listIds),
            'recipients' => count($record->recipients),
            'send_at' => $record->sendAt?->format(DATE_ATOM),
            'tracking' => $record->tracking->value,
        ]);

        return new DispatchResult($this->service(), 'log:'.$record->id, $record->sendAt instanceof \DateTimeImmutable ? DispatchState::Scheduled : DispatchState::Sent);
    }

    /**
     * The records dispatched so far, oldest first.
     *
     * @return list<SendRecord>
     */
    public function dispatched(): array
    {
        return $this->dispatched;
    }
}
