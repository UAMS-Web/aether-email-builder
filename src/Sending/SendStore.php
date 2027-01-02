<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Sending;

use DateTimeImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;
use UAMSWeb\Aether\EmailBuilder\Archive\ArchivedSend;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchFailed;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchResult;
use UAMSWeb\Aether\EmailBuilder\Dispatch\DispatchState;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Recipient;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Tracking;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;

/**
 * Keeps each campaign's approval and each frozen send as JSON files on a filesystem disk.
 *
 * A send file holds the compiled message, the list identifiers, the sender, the schedule, the
 * tracking and what became of it, and nothing rewrites its message once frozen: a later edit to
 * the campaign changes only the campaign. A list send's file holds no recipient address. A
 * one-off send's pasted addresses are kept, apart from the campaign, until its send is dispatched,
 * and then only their count and hash remain. A one-off recipient's opt-out from a site is a file
 * named by the hash of the address, which holds no address.
 */
final readonly class SendStore
{
    /**
     * The store.
     *
     * @param  Filesystem  $disk  The disk the files are kept on.
     * @param  string  $prefix  The folder on the disk, without a trailing slash.
     */
    public function __construct(
        private Filesystem $disk,
        private string $prefix = 'aether-email-builder',
    ) {}

    /**
     * A campaign's latest approval decision, or null when there is none.
     *
     * @param  string  $campaignId  The campaign's identifier.
     *
     * @throws RuntimeException When the stored decision cannot be read.
     */
    public function approval(string $campaignId): ?Approval
    {
        $data = $this->read($this->approvalPath($campaignId));
        if ($data === null) {
            return null;
        }

        return new Approval(
            ApprovalStatus::from(self::string($data, 'status')),
            self::string($data, 'user'),
            new DateTimeImmutable(self::string($data, 'at')),
            self::string($data, 'reason'),
            self::string($data, 'fingerprint'),
        );
    }

    /**
     * Record a campaign's approval decision, replacing the last.
     *
     * @param  string  $campaignId  The campaign's identifier.
     * @param  Approval  $approval  The decision.
     */
    public function decide(string $campaignId, Approval $approval): void
    {
        $this->write($this->approvalPath($campaignId), [
            'campaign' => $campaignId,
            'status' => $approval->status->value,
            'user' => $approval->userId,
            'at' => $approval->at->format(DATE_ATOM),
            'reason' => $approval->reason,
            'fingerprint' => $approval->fingerprint,
        ]);
    }

    /**
     * The identifiers of every user who has saved a campaign.
     *
     * @param  string  $campaignId  The campaign's identifier.
     * @return list<string>
     *
     * @throws RuntimeException When the stored list cannot be read.
     */
    public function contributors(string $campaignId): array
    {
        $users = $this->read($this->contributorsPath($campaignId))['users'] ?? [];

        return is_array($users) ? array_values(array_filter($users, is_string(...))) : [];
    }

    /**
     * Record that a user saved a campaign, so they cannot review it.
     *
     * @param  string  $campaignId  The campaign's identifier.
     * @param  string  $userId  The user's identifier.
     */
    public function addContributor(string $campaignId, string $userId): void
    {
        $users = $this->contributors($campaignId);
        if (! in_array($userId, $users, true)) {
            $this->write($this->contributorsPath($campaignId), ['campaign' => $campaignId, 'users' => [...$users, $userId]]);
        }
    }

    /**
     * The addresses pasted for a campaign's next one-off send, or none.
     *
     * @param  string  $campaignId  The campaign's identifier.
     * @return list<Recipient>
     *
     * @throws RuntimeException When the stored addresses cannot be read.
     */
    public function recipients(string $campaignId): array
    {
        return self::recipientsIn($this->read($this->recipientsPath($campaignId))['recipients'] ?? null);
    }

    /**
     * Keep the addresses for a campaign's next one-off send, replacing any before; none removes them.
     *
     * @param  string  $campaignId  The campaign's identifier.
     * @param  list<Recipient>  $recipients  The recipients.
     */
    public function setRecipients(string $campaignId, array $recipients): void
    {
        $path = $this->recipientsPath($campaignId);
        if ($recipients === []) {
            $this->disk->delete($path);

            return;
        }

        $this->write($path, ['campaign' => $campaignId, 'recipients' => self::recipientRows($recipients)]);
    }

    /**
     * Freeze a send: write its record, which nothing rewrites afterward but its outcome.
     *
     * @param  SendRecord  $record  The send.
     * @param  string  $campaignId  The campaign's identifier.
     * @param  string  $site  The handle of the site it is sent from.
     * @param  string  $sentBy  The identifier of the user who sent it.
     * @param  string  $approvedBy  The identifier of the user who approved it.
     * @param  array<string, mixed>  $values  The campaign's field values, which the send is checked against again when it is due.
     * @param  string  $template  The handle of the campaign's template.
     * @param  list<array<string, mixed>>|null  $blocks  The blocks the message was compiled from, with what each content block listed.
     *
     * @throws RuntimeException When a send of this identifier is already frozen.
     */
    public function freeze(SendRecord $record, string $campaignId, string $site, string $sentBy, string $approvedBy, array $values = [], string $template = '', ?array $blocks = null): void
    {
        $path = $this->sendPath($record->id);
        if ($this->disk->exists($path)) {
            throw new RuntimeException("The send '{$record->id}' is already frozen.");
        }

        // List a scheduled send under its campaign, so it can be canceled before its time. It is
        // listed first: a listed send with no record is ignored, and one not listed is stranded
        if ($record->sendAt instanceof DateTimeImmutable) {
            $this->write($this->scheduledPath($campaignId), ['campaign' => $campaignId, 'sends' => [...$this->scheduledIn($campaignId, ['frozen', 'dispatching']), $record->id]]);
        }

        $this->write($path, [
            'id' => $record->id,
            'campaign' => $campaignId,
            'site' => $site,
            'title' => $record->title,
            'subject' => $record->message->subject,
            'preheader' => $record->message->preheader,
            'html' => $record->message->html->html,
            'text' => $record->message->text,
            'lists' => $record->listIds,
            'sender' => ['name' => $record->sender->name, 'email' => $record->sender->email, 'reply_to' => $record->sender->replyTo],
            'send_at' => $record->sendAt?->format(DATE_ATOM),
            'tracking' => $record->tracking->value,
            'shared_values' => $record->sharedValues,
            'recipients' => self::recipientRows($record->recipients),
            'fields' => $record->fields,
            'values' => $values,
            'template' => $template,
            'blocks' => $blocks,
            'sent_by' => $sentBy,
            'approved_by' => $approvedBy,
            'frozen_at' => (new DateTimeImmutable)->format(DATE_ATOM),
            'outcome' => ['state' => 'frozen'],
        ]);
    }

    /**
     * The scheduled sends of a campaign that are still waiting for their time, oldest first.
     *
     * @param  string  $campaignId  The campaign's identifier.
     * @return list<string> The sends' identifiers.
     *
     * @throws RuntimeException When a stored file cannot be read.
     */
    public function waiting(string $campaignId): array
    {
        return $this->scheduledIn($campaignId, ['frozen']);
    }

    /**
     * A campaign's sends that have not ended: each scheduled one, and the one its approval was used for.
     *
     * @param  string  $campaignId  The campaign's identifier.
     * @return list<string> The sends' identifiers.
     *
     * @throws RuntimeException When a stored send cannot be read.
     */
    public function unfinished(string $campaignId): array
    {
        $approval = $this->approval($campaignId);
        $last = $approval?->status === ApprovalStatus::Sent ? $approval->reason : '';
        $sends = $this->scheduledIn($campaignId, ['frozen', 'dispatching']);

        return $last !== '' && ! in_array($last, $sends, true) && in_array($this->outcome($last)['state'] ?? null, ['frozen', 'dispatching'], true)
            ? [...$sends, $last]
            : $sends;
    }

    /**
     * A campaign's scheduled sends in one of some states.
     *
     * @param  string  $campaignId  The campaign's identifier.
     * @param  list<string>  $states  The states.
     * @return list<string> The sends' identifiers, oldest first.
     *
     * @throws RuntimeException When a stored send cannot be read.
     */
    private function scheduledIn(string $campaignId, array $states): array
    {
        $sends = $this->read($this->scheduledPath($campaignId))['sends'] ?? [];

        return is_array($sends)
            ? array_values(array_filter($sends, fn (mixed $id): bool => is_string($id) && in_array($this->outcome($id)['state'] ?? null, $states, true)))
            : [];
    }

    /**
     * Record that a scheduled send was canceled before its time, so its job leaves it alone.
     *
     * @param  string  $id  The send's identifier.
     * @param  string  $userId  The identifier of the user who canceled it.
     */
    public function canceled(string $id, string $userId): void
    {
        $this->setOutcome($id, ['state' => 'canceled', 'by' => $userId, 'at' => (new DateTimeImmutable)->format(DATE_ATOM)]);
    }

    /**
     * A frozen send, as the dispatcher receives it, or null when there is none to dispatch.
     *
     * A one-off send whose addresses are purged can no longer be dispatched, so it is none.
     *
     * @param  string  $id  The send's identifier.
     *
     * @throws RuntimeException When the stored send cannot be read.
     */
    public function record(string $id): ?SendRecord
    {
        $data = $this->read($this->sendPath($id));
        if ($data === null || (is_array($data['recipients'] ?? null) && ! array_is_list($data['recipients']))) {
            return null;
        }

        $sender = is_array($data['sender'] ?? null) ? $data['sender'] : [];
        $lists = is_array($data['lists'] ?? null) ? array_values(array_filter($data['lists'], is_string(...))) : [];
        $shared = is_array($data['shared_values'] ?? null) ? array_filter($data['shared_values'], is_string(...)) : [];
        $sendAt = $data['send_at'] ?? null;

        return new SendRecord(
            self::string($data, 'id'),
            self::string($data, 'title'),
            new CompiledCampaign(self::string($data, 'subject'), self::string($data, 'preheader'), new CompiledEmail(self::string($data, 'html')), self::string($data, 'text')),
            $lists,
            new Sender(self::string($sender, 'name'), self::string($sender, 'email'), self::string($sender, 'reply_to')),
            is_string($sendAt) ? new DateTimeImmutable($sendAt) : null,
            Tracking::from(self::string($data, 'tracking')),
            array_filter($shared, is_string(...), ARRAY_FILTER_USE_KEY),
            self::recipientsIn($data['recipients'] ?? null),
            is_string($data['site'] ?? null) ? $data['site'] : '',
            self::fieldsIn($data['fields'] ?? null),
        );
    }

    /**
     * The campaign a send was frozen from, as it stood then, or null when there is no such send.
     *
     * A send frozen before its campaign's values were kept has none of them, no template and no blocks.
     *
     * @param  string  $id  The send's identifier.
     * @return array{id: string, values: array<string, mixed>, template: string, blocks: list<array<string, mixed>>|null}|null
     *
     * @throws RuntimeException When the stored send cannot be read.
     */
    public function frozenCampaign(string $id): ?array
    {
        $data = $this->read($this->sendPath($id));

        return $data === null ? null : [
            'id' => self::string($data, 'campaign'),
            'values' => self::named($data['values'] ?? null),
            'template' => is_string($data['template'] ?? null) ? $data['template'] : '',
            'blocks' => is_array($data['blocks'] ?? null) ? array_values(array_map(self::named(...), $data['blocks'])) : null,
        ];
    }

    /**
     * Record that an address asked a site's one-off sends to stop, by its hash alone.
     *
     * @param  string  $site  The site's handle.
     * @param  string  $email  The address.
     *
     * @throws RuntimeException When it cannot be recorded.
     */
    public function optOut(string $site, string $email): void
    {
        $this->write($this->optOutPath($site, $email), ['at' => (new DateTimeImmutable)->format(DATE_ATOM)]);
    }

    /**
     * Whether an address has asked a site's one-off sends to stop.
     *
     * @param  string  $site  The site's handle.
     * @param  string  $email  The address.
     *
     * @throws RuntimeException When the site's handle cannot be a folder name.
     */
    public function optedOut(string $site, string $email): bool
    {
        return $this->disk->exists($this->optOutPath($site, $email));
    }

    /**
     * Reduce a frozen send's addresses to their count and hash, and drop the campaign's pasted
     * addresses when they are the ones that were frozen.
     *
     * A list send, or one already purged, is left as it is.
     *
     * @param  string  $id  The send's identifier.
     * @param  bool  $keepPasted  Whether to keep the campaign's pasted addresses, for a send that never left.
     *
     * @throws RuntimeException When there is no such send.
     */
    public function purgeRecipients(string $id, bool $keepPasted = false): void
    {
        $path = $this->sendPath($id);
        $data = $this->read($path) ?? throw new RuntimeException("There is no frozen send '{$id}'.");
        $recipients = $data['recipients'] ?? null;
        if (! is_array($recipients) || ! array_is_list($recipients) || $recipients === []) {
            return;
        }

        $frozen = self::recipientsIn($recipients);
        $hash = Recipient::hash($frozen);
        $data['recipients'] = ['count' => count($frozen), 'hash' => $hash];
        $this->write($path, $data);

        // A paste made after this send was frozen is for the next one, so only the same addresses go
        $campaignId = $data['campaign'] ?? null;
        if (! $keepPasted && is_string($campaignId) && $this->recipients($campaignId) !== [] && Recipient::hash($this->recipients($campaignId)) === $hash) {
            $this->disk->delete($this->recipientsPath($campaignId));
        }
    }

    /**
     * Who made a send, its campaign's title and whether it had a time set, or null when there is no such send.
     *
     * @param  string  $id  The send's identifier.
     * @return array{user: string, title: string, scheduled: bool}|null The user's identifier, the title and whether it had a time set.
     *
     * @throws RuntimeException When the stored send cannot be read.
     */
    public function madeBy(string $id): ?array
    {
        $data = $this->read($this->sendPath($id));

        return $data === null
            ? null
            : ['user' => self::string($data, 'sent_by'), 'title' => self::string($data, 'title'), 'scheduled' => is_string($data['send_at'] ?? null)];
    }

    /**
     * What became of a frozen send: its state and, once dispatched, the service's answer.
     *
     * @param  string  $id  The send's identifier.
     * @return array<string, mixed>|null The outcome, or null when there is no such send.
     */
    public function outcome(string $id): ?array
    {
        $data = $this->read($this->sendPath($id));
        $outcome = $data['outcome'] ?? null;
        if (! is_array($outcome)) {
            return null;
        }

        /** @var array<string, mixed> $outcome */
        return $outcome;
    }

    /**
     * Record that a send is being handed to the service, so a run that dies before the answer
     * leaves it marked as possibly sent rather than as never tried.
     *
     * @param  string  $id  The send's identifier.
     */
    public function dispatching(string $id): void
    {
        $this->setOutcome($id, ['state' => 'dispatching', 'at' => (new DateTimeImmutable)->format(DATE_ATOM)]);
    }

    /**
     * Record that a send was not handed to the service, because preflight blocked it when it was due.
     *
     * @param  string  $id  The send's identifier.
     * @param  list<Finding>  $blockers  Each blocker, whose rule, message and authority are kept.
     */
    public function blocked(string $id, array $blockers): void
    {
        $this->setOutcome($id, [
            'state' => 'blocked',
            'blockers' => array_map(static fn (Finding $finding): array => ['rule' => $finding->rule, 'message' => $finding->message, 'authority' => $finding->authority], $blockers),
            'at' => (new DateTimeImmutable)->format(DATE_ATOM),
        ]);
    }

    /**
     * Record that the queue refused a frozen send's job, so nothing was sent.
     *
     * @param  string  $id  The send's identifier.
     * @param  Throwable  $error  The queue's error.
     */
    public function notQueued(string $id, Throwable $error): void
    {
        $this->setOutcome($id, ['state' => 'not_queued', 'error' => $error::class.': '.$error->getMessage(), 'at' => (new DateTimeImmutable)->format(DATE_ATOM)]);
    }

    /**
     * Record that a send's job failed outside the dispatcher's own failures.
     *
     * A send already handed to the service may have gone, so it reads as uncertain; one that
     * never reached the dispatcher reads as not dispatched.
     *
     * @param  string  $id  The send's identifier.
     * @param  Throwable  $error  The job's error.
     */
    public function jobFailed(string $id, Throwable $error): void
    {
        $state = ($this->outcome($id)['state'] ?? null) === 'frozen' ? 'not_dispatched' : 'uncertain';
        $this->setOutcome($id, ['state' => $state, 'error' => $error::class.': '.$error->getMessage(), 'at' => (new DateTimeImmutable)->format(DATE_ATOM)]);
    }

    /**
     * Record the service's answer to a send.
     *
     * @param  string  $id  The send's identifier.
     * @param  DispatchResult  $result  What the service reported.
     */
    public function dispatched(string $id, DispatchResult $result): void
    {
        $this->setOutcome($id, ['state' => $result->state->value, 'service' => $result->service, 'reference' => $result->reference, 'recipients' => $result->recipients, 'rejected' => $result->rejected, 'suppressed' => $result->suppressed, 'at' => (new DateTimeImmutable)->format(DATE_ATOM)]);
        $this->list($id);
    }

    /**
     * The newest send of a campaign that has gone out, or null when none has.
     *
     * A scheduled send has not gone out before its time. A one-off send is read as any other;
     * what is returned holds none of its addresses.
     *
     * @param  string  $campaignId  The campaign's identifier.
     *
     * @throws RuntimeException When a stored file cannot be read.
     */
    public function archived(string $campaignId): ?ArchivedSend
    {
        $sends = $this->read($this->archivePath($campaignId))['sends'] ?? [];
        $newest = null;
        $newestAt = null;
        foreach (is_array($sends) ? $sends : [] as $id) {
            $data = is_string($id) ? $this->read($this->sendPath($id)) : null;
            $at = $data === null ? null : self::wentOut($data);

            // The send that went out last, which is not always the one handed over last
            if ($data !== null && $at instanceof DateTimeImmutable && (! $newestAt instanceof DateTimeImmutable || $at >= $newestAt)) {
                [$newest, $newestAt] = [$data, $at];
            }
        }

        if ($newest === null) {
            return null;
        }

        $shared = is_array($newest['shared_values'] ?? null) ? array_filter($newest['shared_values'], is_string(...)) : [];

        return new ArchivedSend(
            self::string($newest, 'site'),
            self::string($newest, 'subject'),
            self::string($newest, 'preheader'),
            self::string($newest, 'html'),
            array_filter($shared, is_string(...), ARRAY_FILTER_USE_KEY),
        );
    }

    /**
     * Record that the service refused a send, or may have taken it without confirming.
     *
     * @param  string  $id  The send's identifier.
     * @param  DispatchFailed  $failure  The failure.
     */
    public function failed(string $id, DispatchFailed $failure): void
    {
        $this->setOutcome($id, ['state' => $failure->uncertain ? 'uncertain' : 'refused', 'service' => $failure->service, 'answer' => $failure->answer, 'at' => (new DateTimeImmutable)->format(DATE_ATOM)]);
    }

    /**
     * Start a one-off send's batches, so each one's progress has a place to be recorded.
     *
     * @param  string  $id  The send's identifier.
     * @param  int  $count  How many batches there are.
     * @param  int  $size  How many recipients a batch holds.
     *
     * @throws RuntimeException When there is no such send.
     */
    public function startBatches(string $id, int $count, int $size): void
    {
        $path = $this->sendPath($id);
        $data = $this->read($path) ?? throw new RuntimeException("There is no frozen send '{$id}'.");
        $data['batches'] = ['count' => $count, 'size' => $size, 'items' => []];
        $this->write($path, $data);
    }

    /**
     * How a one-off send's batches stand, or null when it has none.
     *
     * @param  string  $id  The send's identifier.
     * @return array{count: int, size: int, items: array<int, array{state: string, sent: int, rejected: int, suppressed: int, missed: list<array{email: string, name: string}>, answer: string}>}|null
     *
     * @throws RuntimeException When the stored send cannot be read.
     */
    public function batches(string $id): ?array
    {
        $batches = $this->read($this->sendPath($id))['batches'] ?? null;
        if (! is_array($batches) || ! is_int($batches['count'] ?? null) || ! is_int($batches['size'] ?? null) || ! is_array($batches['items'] ?? null)) {
            return null;
        }

        $items = [];
        foreach ($batches['items'] as $position => $item) {
            if (! is_array($item) || ! is_string($item['state'] ?? null)) {
                continue;
            }

            $items[(int) $position] = [
                'state' => $item['state'],
                'sent' => is_int($item['sent'] ?? null) ? $item['sent'] : 0,
                'rejected' => is_int($item['rejected'] ?? null) ? $item['rejected'] : 0,
                'suppressed' => is_int($item['suppressed'] ?? null) ? $item['suppressed'] : 0,
                'missed' => array_map(static fn (Recipient $recipient): array => ['email' => $recipient->email, 'name' => $recipient->name], self::recipientsIn($item['missed'] ?? null)),
                'answer' => is_string($item['answer'] ?? null) ? $item['answer'] : '',
            ];
        }

        return ['count' => $batches['count'], 'size' => $batches['size'], 'items' => $items];
    }

    /**
     * Mark a batch as begun, before its first message goes out, so a run that dies leaves it marked.
     *
     * A batch that already has a mark is left as it is and is not marked again: whoever asks
     * again must not send it.
     *
     * @param  string  $id  The send's identifier.
     * @param  int  $batch  The batch's position, counting from zero.
     * @return bool Whether this call marked it, so the caller may send it.
     *
     * @throws RuntimeException When there is no such send or its batches were never started.
     */
    public function beginBatch(string $id, int $batch): bool
    {
        $path = $this->sendPath($id);
        $data = $this->read($path) ?? throw new RuntimeException("There is no frozen send '{$id}'.");
        $batches = $data['batches'] ?? null;
        if (! is_array($batches) || ! is_array($batches['items'] ?? null)) {
            throw new RuntimeException("The send '{$id}' has no batches.");
        }

        if (isset($batches['items'][$batch])) {
            return false;
        }

        $batches['items'][$batch] = ['state' => 'started', 'sent' => 0, 'rejected' => 0, 'suppressed' => 0, 'missed' => [], 'answer' => ''];
        $data['batches'] = $batches;
        $this->write($path, $data);

        return true;
    }

    /**
     * Record how a batch ended, unless it has already ended.
     *
     * @param  string  $id  The send's identifier.
     * @param  int  $batch  The batch's position, counting from zero.
     * @param  string  $state  `done` for a batch that ran to its end, `uncertain` for one that may have sent some messages it did not confirm, `refused` for one nobody was sent to.
     * @param  int  $sent  How many messages are known to have gone.
     * @param  int  $rejected  How many recipients the mail server refused one by one.
     * @param  int  $suppressed  How many recipients were dropped for opting out, bouncing or complaining.
     * @param  list<Recipient>  $missed  The recipients who were not sent to, or who may not have been.
     * @param  string  $answer  Why it ended so, without any address.
     * @return bool Whether this call ended it, and so is the one to go on to the next batch.
     *
     * @throws RuntimeException When there is no such send or its batches were never started.
     */
    public function endBatch(string $id, int $batch, string $state, int $sent, int $rejected, int $suppressed, array $missed, string $answer): bool
    {
        $path = $this->sendPath($id);
        $data = $this->read($path) ?? throw new RuntimeException("There is no frozen send '{$id}'.");
        $batches = $data['batches'] ?? null;
        if (! is_array($batches) || ! is_array($batches['items'] ?? null)) {
            throw new RuntimeException("The send '{$id}' has no batches.");
        }

        // A batch that has ended stays as it ended: a run that comes late must not change it
        $item = $batches['items'][$batch] ?? null;
        $current = is_array($item) ? ($item['state'] ?? null) : null;
        if ($current !== null && $current !== 'started') {
            return false;
        }

        $batches['items'][$batch] = ['state' => $state, 'sent' => $sent, 'rejected' => $rejected, 'suppressed' => $suppressed, 'missed' => self::recipientRows($missed), 'answer' => $answer];
        $data['batches'] = $batches;
        $this->write($path, $data);

        return true;
    }

    /**
     * Give a one-off send its outcome once its last batch has ended, from what every batch came to.
     *
     * A send whose batches all finished is `sent`, with the counts added up. One with a batch that
     * may have sent messages it did not confirm, or that nobody was sent to, is `uncertain` and keeps
     * the recipients who may have been missed, as the one place an address outlives the send: a person
     * has to be able to act on them. One that sent nothing at all is `refused`.
     *
     * @param  string  $id  The send's identifier.
     * @param  string  $service  The sending service's name.
     * @return string The send's state.
     *
     * @throws RuntimeException When there is no such send or its batches were never started.
     */
    public function finishBatches(string $id, string $service): string
    {
        $batches = $this->batches($id) ?? throw new RuntimeException("The send '{$id}' has no batches.");
        $sent = 0;
        $rejected = 0;
        $suppressed = 0;
        $missed = [];
        $unfinished = 0;
        $unconfirmed = 0;
        foreach ($batches['items'] as $item) {
            $sent += $item['sent'];
            $rejected += $item['rejected'];
            $suppressed += $item['suppressed'];
            $unfinished += $item['state'] === 'done' ? 0 : 1;
            $unconfirmed += $item['state'] === 'uncertain' ? 1 : 0;
            array_push($missed, ...$item['missed']);
        }

        // Once it has an outcome the progress is no longer needed, and the missed addresses live in the outcome alone
        $path = $this->sendPath($id);
        $data = $this->read($path) ?? throw new RuntimeException("There is no frozen send '{$id}'.");
        unset($data['batches']);
        $this->write($path, $data);

        if ($unfinished === 0 && $sent > 0) {
            $this->dispatched($id, new DispatchResult($service, "mailer:{$id}", DispatchState::Sent, $sent, $rejected, $suppressed));

            return 'sent';
        }

        if ($sent === 0 && $unfinished === 0) {
            $this->setOutcome($id, ['state' => 'refused', 'service' => $service, 'answer' => "every one of the {$rejected} recipients the mail server was asked to send to was refused, or had opted out, bounced or complained, so nobody was sent to.", 'at' => (new DateTimeImmutable)->format(DATE_ATOM)]);

            return 'refused';
        }

        // Nothing is uncertain when no batch may have sent a message it did not confirm and none went
        $state = $unconfirmed === 0 && $sent === 0 ? 'refused' : 'uncertain';
        $answer = "{$unfinished} of {$batches['count']} batches did not finish cleanly, so ".count($missed)." recipients may have been missed, and {$sent} messages are known to have gone.";
        $this->setOutcome($id, ['state' => $state, 'service' => $service, 'answer' => $answer, 'recipients' => $sent, 'rejected' => $rejected, 'suppressed' => $suppressed, 'missed' => $missed, 'at' => (new DateTimeImmutable)->format(DATE_ATOM)]);

        return $state;
    }

    /**
     * List a send under its campaign, for the archive, when the email it froze links there.
     *
     * A send compiled while the archive was off has no link, so it is never published, even
     * once the archive is on again. The send has gone out whatever happens here, so a failure
     * is logged rather than thrown, which would read as a failed send and invite another.
     *
     * @param  string  $id  The send's identifier.
     */
    private function list(string $id): void
    {
        try {
            $data = $this->read($this->sendPath($id)) ?? [];
            $campaignId = $data['campaign'] ?? null;
            if (! is_string($campaignId) || ! str_contains(self::string($data, 'html'), 'class="aeb-webversion"')) {
                return;
            }

            $path = $this->archivePath($campaignId);
            Cache::lock('aether-email-builder:archive:'.$campaignId, 30)->block(10, function () use ($path, $campaignId, $id): void {
                $sends = $this->read($path)['sends'] ?? [];
                $this->write($path, ['campaign' => $campaignId, 'sends' => [...(is_array($sends) ? array_values($sends) : []), $id]]);
            });
        } catch (Throwable $throwable) {
            Log::error("The send '{$id}' went out but could not be listed for its archive page: {$throwable->getMessage()}", ['send' => $id, 'exception' => $throwable]);
        }
    }

    /**
     * When a listed send went out, or null while it has not: taken by the service, and past
     * its time when it was scheduled.
     *
     * @param  array<string, mixed>  $data  The stored send.
     */
    private static function wentOut(array $data): ?DateTimeImmutable
    {
        $outcome = is_array($data['outcome'] ?? null) ? $data['outcome'] : [];
        $state = DispatchState::tryFrom(is_string($outcome['state'] ?? null) ? $outcome['state'] : '');
        if (! $state instanceof DispatchState) {
            return null;
        }

        $at = $state === DispatchState::Scheduled ? ($data['send_at'] ?? null) : ($outcome['at'] ?? null);
        $at = is_string($at) ? new DateTimeImmutable($at) : null;

        return $state === DispatchState::Scheduled && $at > now() ? null : $at;
    }

    /**
     * The path of a campaign's listed sends.
     *
     * @param  string  $campaignId  The campaign's identifier.
     */
    private function archivePath(string $campaignId): string
    {
        return $this->prefix.'/archive/'.self::safe($campaignId).'.json';
    }

    /**
     * Replace a frozen send's outcome, leaving the rest of it as frozen.
     *
     * @param  string  $id  The send's identifier.
     * @param  array<string, mixed>  $outcome  The outcome.
     *
     * @throws RuntimeException When there is no such send.
     */
    private function setOutcome(string $id, array $outcome): void
    {
        $path = $this->sendPath($id);
        $data = $this->read($path) ?? throw new RuntimeException("There is no frozen send '{$id}'.");
        $data['outcome'] = $outcome;
        $this->write($path, $data);
    }

    /**
     * The path of a campaign's approval file.
     *
     * @param  string  $campaignId  The campaign's identifier.
     */
    private function approvalPath(string $campaignId): string
    {
        return $this->prefix.'/approvals/'.self::safe($campaignId).'.json';
    }

    /**
     * The path of a campaign's contributors file.
     *
     * @param  string  $campaignId  The campaign's identifier.
     */
    private function contributorsPath(string $campaignId): string
    {
        return $this->prefix.'/contributors/'.self::safe($campaignId).'.json';
    }

    /**
     * Where an address's opt-out from a site is recorded: a file named by its hash, so no address is stored.
     *
     * @param  string  $site  The site's handle.
     * @param  string  $email  The address.
     *
     * @throws RuntimeException When the site's handle cannot be a folder name.
     */
    private function optOutPath(string $site, string $email): string
    {
        return $this->prefix.'/opt-outs/'.self::safe($site).'/'.hash('sha256', strtolower(trim($email))).'.json';
    }

    /**
     * The path of a campaign's scheduled sends.
     *
     * @param  string  $campaignId  The campaign's identifier.
     */
    private function scheduledPath(string $campaignId): string
    {
        return $this->prefix.'/scheduled/'.self::safe($campaignId).'.json';
    }

    /**
     * The path of a campaign's pasted addresses.
     *
     * @param  string  $campaignId  The campaign's identifier.
     */
    private function recipientsPath(string $campaignId): string
    {
        return $this->prefix.'/recipients/'.self::safe($campaignId).'.json';
    }

    /**
     * A stored object's values by name; anything else holds none.
     *
     * @param  mixed  $value  The stored value.
     * @return array<string, mixed>
     */
    private static function named(mixed $value): array
    {
        return is_array($value) ? array_filter($value, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }

    /**
     * The host's field values a send was frozen with, or none.
     *
     * @param  mixed  $value  The stored value.
     * @return array{campaign: array<string, mixed>, lists: array<string, array<string, mixed>>}
     */
    private static function fieldsIn(mixed $value): array
    {
        $fields = self::named($value);

        return ['campaign' => self::named($fields['campaign'] ?? null), 'lists' => array_map(self::named(...), self::named($fields['lists'] ?? null))];
    }

    /**
     * Recipients as stored rows.
     *
     * @param  list<Recipient>  $recipients  The recipients.
     * @return list<array{email: string, name: string}>
     */
    private static function recipientRows(array $recipients): array
    {
        return array_map(static fn (Recipient $recipient): array => ['email' => $recipient->email, 'name' => $recipient->name], $recipients);
    }

    /**
     * Stored rows as recipients; anything but a list of rows is none.
     *
     * @param  mixed  $rows  The stored value.
     * @return list<Recipient>
     *
     * @throws RuntimeException When a row is not a recipient.
     */
    private static function recipientsIn(mixed $rows): array
    {
        if (! is_array($rows) || ! array_is_list($rows)) {
            return [];
        }

        $recipients = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('A stored recipient is not an address and name.');
            }

            try {
                $recipients[] = new Recipient(self::string($row, 'email'), self::string($row, 'name'));
            } catch (InvalidArgumentException $invalidArgumentException) {
                throw new RuntimeException('A stored recipient is not a valid address.', previous: $invalidArgumentException);
            }
        }

        return $recipients;
    }

    /**
     * The path of a send's file.
     *
     * @param  string  $id  The send's identifier.
     */
    private function sendPath(string $id): string
    {
        return $this->prefix.'/sends/'.self::safe($id).'.json';
    }

    /**
     * An identifier as a file name: one that cannot leave the folder or name another file.
     *
     * @param  string  $id  The identifier.
     *
     * @throws RuntimeException When it holds a character a file name here cannot.
     */
    private static function safe(string $id): string
    {
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $id) !== 1) {
            throw new RuntimeException("The identifier '{$id}' cannot name a stored file.");
        }

        return $id;
    }

    /**
     * Read a JSON file, or null when it does not exist.
     *
     * @param  string  $path  The file.
     * @return array<string, mixed>|null
     *
     * @throws RuntimeException When the file is not a JSON object.
     */
    private function read(string $path): ?array
    {
        $json = $this->disk->get($path);
        if ($json === null) {
            return null;
        }

        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new RuntimeException("The stored file '{$path}' is not valid JSON.", previous: $jsonException);
        }

        if (! is_array($data)) {
            throw new RuntimeException("The stored file '{$path}' is not a JSON object.");
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * Write a JSON file.
     *
     * @param  string  $path  The file.
     * @param  array<string, mixed>  $data  Its contents.
     *
     * @throws RuntimeException When the disk refuses the write.
     */
    private function write(string $path, array $data): void
    {
        if (! $this->disk->put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
            throw new RuntimeException("The file '{$path}' could not be written.");
        }
    }

    /**
     * A text value of a stored object.
     *
     * @param  array<mixed>  $data  The object.
     * @param  string  $key  The key.
     *
     * @throws RuntimeException When it is missing or not text.
     */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value)) {
            throw new RuntimeException("A stored file is missing its '{$key}'.");
        }

        return $value;
    }
}
