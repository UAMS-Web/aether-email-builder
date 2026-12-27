<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Sending;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Statamic\Auth\User;
use Statamic\Entries\Collection as EntryCollection;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use Statamic\Facades\Site;
use Statamic\Facades\User as Users;
use Statamic\Fields\Blueprint;
use Statamic\Sites\Site as SiteObject;
use Throwable;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignSource;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Recipient;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Tracking;
use UAMSWeb\Aether\EmailBuilder\Jobs\DispatchCampaignSend;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;

/**
 * Approves, rejects and sends a campaign.
 *
 * An approval is of the send record the campaign would make as it stood, held as a fingerprint:
 * any change to what would be sent voids it. Nobody who has saved a campaign approves or rejects
 * it, and nothing with a preflight blocker is approved or sent. Sending
 * freezes the compiled message onto a send record and queues its dispatch; the approval is then
 * used up, so a second send needs a second approval. What was frozen is checked once more before
 * it is dispatched, against the rules, the lists and the settings as they are by then.
 *
 * A campaign goes to its lists, or, as a one-off, to addresses pasted for it. The pasted addresses
 * are kept in the send store rather than on the campaign, the approval covers them, and pasting
 * them counts as editing the campaign.
 */
final readonly class CampaignSending
{
    /**
     * The campaign field that says whom it goes to.
     */
    public const string AUDIENCE_FIELD = 'audience';

    /**
     * The audience of a campaign sent to its lists.
     */
    public const string TO_LISTS = 'lists';

    /**
     * The audience of a one-off campaign sent to pasted addresses.
     */
    public const string TO_ADDRESSES = 'addresses';

    /**
     * The campaign field that makes replies go to its author.
     */
    public const string REPLY_TO_AUTHOR_FIELD = 'reply_to_author';

    /**
     * The rule identifier of a due send whose campaign is gone.
     */
    public const string CAMPAIGN_GONE = 'send.campaign_exists';

    /**
     * The rule identifier of a due send whose lists are no longer the ones approved.
     */
    public const string LISTS_CHANGED = 'send.lists_as_approved';

    /**
     * The rule identifier of a due send whose sender is no longer the one approved.
     */
    public const string SENDER_CHANGED = 'send.sender_as_approved';

    /**
     * The rule identifier of a due send that lists something no longer public, or that cannot be checked.
     */
    public const string CONTENT_WITHDRAWN = 'send.content_public';

    /**
     * The rule identifier of a due send whose campaign was rejected after it was sent.
     */
    public const string REJECTED = 'send.not_rejected';

    /**
     * The authority of the blockers a due send can have beside the rules'.
     */
    private const string APPROVAL = 'The approval: only what was approved, and can still be checked, is sent';

    /**
     * The service.
     *
     * @param  CampaignCompiler  $compiler  Compiles a campaign.
     * @param  CampaignPreflight  $preflight  Checks a campaign.
     * @param  CampaignLists  $lists  The list registry.
     * @param  Senders  $senders  The approved senders.
     * @param  SendStore  $store  Where approvals and sends are kept.
     * @param  PreflightRules  $rules  The rules, which name the host's fields an approval covers.
     * @param  ContentSources  $content  The content sets' sources, asked again about what a due send lists.
     */
    public function __construct(
        private CampaignCompiler $compiler,
        private CampaignPreflight $preflight,
        private CampaignLists $lists,
        private Senders $senders,
        private SendStore $store,
        private PreflightRules $rules,
        private ContentSources $content,
    ) {}

    /**
     * Keep the addresses pasted for a one-off campaign, replacing any before; a blank paste removes them.
     *
     * Pasting them changes what would be sent, so it voids an approval and makes the user a
     * contributor, who cannot then approve the campaign.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $pasted  The pasted addresses.
     * @param  string  $userId  The identifier of the user who pasted them.
     * @return int How many recipients are kept.
     *
     * @throws InvalidArgumentException Naming each pasted entry that is not an address, when nothing is kept.
     */
    public function setRecipients(Entry $campaign, string $pasted, string $userId): int
    {
        $recipients = trim($pasted) === '' ? [] : Recipient::parse($pasted);
        $this->store->setRecipients(self::id($campaign), $recipients);
        $this->store->addContributor(self::id($campaign), $userId);

        return count($recipients);
    }

    /**
     * The addresses pasted for a one-off campaign, or none.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<Recipient>
     */
    public function recipients(Entry $campaign): array
    {
        return $this->store->recipients(self::id($campaign));
    }

    /**
     * Whether a campaign is a one-off send to pasted addresses rather than a send to lists.
     *
     * @param  Entry  $campaign  The campaign.
     */
    public static function isOneOff(Entry $campaign): bool
    {
        return $campaign->value(self::AUDIENCE_FIELD) === self::TO_ADDRESSES;
    }

    /**
     * Whether a campaign has a send time that can be read, rather than being sent at once.
     *
     * @param  Entry  $campaign  The campaign.
     */
    public static function isScheduled(Entry $campaign): bool
    {
        try {
            return self::sendAt($campaign) instanceof DateTimeImmutable;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Each preflight blocker of a campaign, with its rule and authority, as the person reads it.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string>
     */
    public function blockers(Entry $campaign): array
    {
        return array_map(
            static fn (Finding $finding): string => "{$finding->message} ({$finding->rule}; {$finding->authority})",
            $this->preflight->check($campaign)->blockers(),
        );
    }

    /**
     * Each blocker of a frozen send now that it is due; none means it can be dispatched.
     *
     * The rules see the campaign as it was frozen, its values, template, blocks and compiled
     * message, so an edit since cannot clear or add a blocker. They see the lists, the settings
     * and anything else they look up as they are now, so a sender or a list that is no longer the
     * one approved is a blocker of its own: the rules would check another than the send goes with.
     *
     * @param  string  $sendId  The send's identifier.
     * @param  SendRecord  $record  The frozen send.
     * @return list<Finding>
     */
    public function dueBlockers(string $sendId, SendRecord $record): array
    {
        // Without its campaign, the rules have nothing to check
        $frozen = $this->store->frozenCampaign($sendId);
        $entry = $frozen === null ? null : Entries::find($frozen['id']);
        if ($frozen === null || ! $entry instanceof Entry) {
            return [Finding::blocker(self::CAMPAIGN_GONE, __('The campaign was deleted before its send was due, so it could not be checked.'), self::APPROVAL)];
        }

        // A send uses its approval up, so a rejection on record was made after it
        $blockers = [];
        if ($this->store->approval($frozen['id'])?->status === ApprovalStatus::Rejected) {
            $blockers[] = Finding::blocker(self::REJECTED, __('The campaign was rejected after it was sent.'), self::APPROVAL);
        }

        // Put the campaign back as it was frozen, on a copy that is never saved
        $campaign = clone $entry;
        if ($frozen['values'] !== []) {
            // The values include those it inherited, so it needs no origin, which may have changed
            $campaign->origin(null);
            $campaign->data($frozen['values']);
            $campaign->blueprint($frozen['template']);
        }

        // The send goes from the frozen sender, and the rules look the sender up again
        $sender = $this->sender($campaign);
        $toAuthor = $campaign->value(self::REPLY_TO_AUTHOR_FIELD) === true;
        if (! $sender instanceof Sender || [$sender->name, $sender->email] !== [$record->sender->name, $record->sender->email] || (! $toAuthor && $sender->replyTo !== $record->sender->replyTo)) {
            $blockers[] = Finding::blocker(self::SENDER_CHANGED, __('The sender was removed from the approved senders, or its name or an address changed, after the campaign was approved.'), self::APPROVAL);
        }

        // A list that is no longer published is one no rule sees, so check that each is still there
        if ($this->sendyListIds($campaign) !== $record->listIds) {
            $blockers[] = Finding::blocker(self::LISTS_CHANGED, __('A list the campaign goes to was unpublished, deleted or given another Sendy list ID after the campaign was approved.'), self::APPROVAL);
        } elseif (! $this->listFieldsHold($campaign, $record->fields['lists'])) {
            $blockers[] = Finding::blocker(self::LISTS_CHANGED, __('A field the approval covers changed on a list the campaign goes to after the campaign was approved.'), self::APPROVAL);
        }

        // The email lists its content as it was approved, so ask whether each item is still public
        $site = $campaign->site();
        if ($frozen['blocks'] !== null && $site instanceof SiteObject) {
            foreach ($this->content->withdrawn($frozen['blocks'], $site) as $reason) {
                $blockers[] = Finding::blocker(self::CONTENT_WITHDRAWN, $reason, self::APPROVAL);
            }
        }

        return [...$blockers, ...$this->preflight->check($campaign, $record->message, $frozen['blocks'])->blockers()];
    }

    /**
     * Each reason a user may not approve a campaign now; none means they may.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $userId  The user's identifier.
     * @return list<string>
     */
    public function approvalRefusals(Entry $campaign, string $userId): array
    {
        return [...$this->contributorRefusals($campaign, $userId), ...$this->incomplete($campaign), ...$this->blockers($campaign)];
    }

    /**
     * Approve a campaign as it stands.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $userId  The approver's identifier.
     *
     * @throws SendRefused When the approver wrote or edited it, its sending fields are incomplete, or it has a preflight blocker.
     */
    public function approve(Entry $campaign, string $userId): void
    {
        $refusals = $this->approvalRefusals($campaign, $userId);
        if ($refusals !== []) {
            throw new SendRefused(__('The campaign was not approved.'), $refusals);
        }

        $this->store->decide(self::id($campaign), new Approval(ApprovalStatus::Approved, $userId, new DateTimeImmutable, '', $this->fingerprint($campaign)));
    }

    /**
     * Reject a campaign, with a reason, and cancel its sends that are still waiting.
     *
     * Whoever made a send that is canceled is emailed the reason, since only the reviewer sees this.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $userId  The reviewer's identifier.
     * @param  string  $reason  Why.
     * @return array{canceled: int, started: int} How many waiting sends were canceled, and how many had started already.
     *
     * @throws InvalidArgumentException When the reason is blank.
     * @throws SendRefused When the reviewer wrote or edited it, or it is being sent at this moment.
     */
    public function reject(Entry $campaign, string $userId, string $reason): array
    {
        $refusals = $this->contributorRefusals($campaign, $userId);
        if ($refusals !== []) {
            throw new SendRefused(__('The campaign was not rejected.'), $refusals);
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException(__('Say why the campaign is rejected.'));
        }

        // Hold the campaign, so a send being made cannot write its own decision over this one
        $lock = Cache::lock('aether-email-builder:campaign-send:'.self::id($campaign), 120);
        if (! $lock->get()) {
            throw new SendRefused(__('The campaign was not rejected.'), [__('A send of this campaign is in progress. Try again in a moment.')]);
        }

        try {
            // Read the sends before the rejection replaces the approval that names the last one, and
            // reject before canceling: a send that comes due in between reads the rejection and stops
            $sends = $this->store->unfinished(self::id($campaign));
            $this->store->decide(self::id($campaign), new Approval(ApprovalStatus::Rejected, $userId, new DateTimeImmutable, $reason, $this->fingerprint($campaign)));
            $canceled = array_filter($sends, fn (string $sendId): bool => $this->cancelWaiting($campaign, $sendId, $userId));
            $started = array_filter(array_diff($sends, $canceled), fn (string $sendId): bool => ($this->store->outcome($sendId)['state'] ?? null) !== 'blocked');
        } finally {
            $lock->release();
        }

        foreach ($canceled as $sendId) {
            app(StoppedSendNotice::class)->stopped($sendId, [__('It was rejected: :reason', ['reason' => $reason])]);
        }

        return ['canceled' => count($canceled), 'started' => count($started)];
    }

    /**
     * The campaign's approval status now: approved only while it is unchanged since approval.
     *
     * @param  Entry  $campaign  The campaign.
     */
    public function status(Entry $campaign): ApprovalStatus
    {
        $approval = $this->store->approval(self::id($campaign));
        if (! $approval instanceof Approval) {
            return ApprovalStatus::Pending;
        }

        if ($approval->status === ApprovalStatus::Approved && ! $approval->approves($this->fingerprint($campaign))) {
            return ApprovalStatus::Pending;
        }

        return $approval->status;
    }

    /**
     * Each reason a campaign cannot be sent now; none means it can.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string>
     */
    public function sendRefusals(Entry $campaign): array
    {
        $reasons = [];
        $approval = $this->store->approval(self::id($campaign));
        if (! $approval instanceof Approval || ! $approval->approves($this->fingerprint($campaign))) {
            $reasons[] = $approval?->status === ApprovalStatus::Approved
                ? __('The campaign changed after it was approved, so it needs approving again.')
                : __('The campaign is not approved.');
        }

        return [...$reasons, ...$this->recordRefusals($campaign), ...$this->blockers($campaign)];
    }

    /**
     * Send an approved campaign: freeze it onto a send record and queue its dispatch.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $userId  The sender's identifier.
     * @return string The send's identifier.
     *
     * @throws SendRefused When it is not approved as it stands, its sending fields are incomplete, or it has a preflight blocker.
     */
    public function send(Entry $campaign, string $userId): string
    {
        // Hold the campaign from the approval check to using the approval up, so two sends at
        // once cannot both read the same approval
        $lock = Cache::lock('aether-email-builder:campaign-send:'.self::id($campaign), 120);
        if (! $lock->get()) {
            throw new SendRefused(__('The campaign was not sent.'), [__('Another send of this campaign is in progress.')]);
        }

        try {
            return $this->sendHeld($campaign, $userId);
        } finally {
            $lock->release();
        }
    }

    /**
     * Send an approved campaign while its send lock is held.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $userId  The sender's identifier.
     * @return string The send's identifier.
     *
     * @throws SendRefused When it is not approved as it stands, its sending fields are incomplete, or it has a preflight blocker.
     */
    private function sendHeld(Entry $campaign, string $userId): string
    {
        $refusals = $this->sendRefusals($campaign);
        $approval = $this->store->approval(self::id($campaign));
        if ($refusals !== [] || ! $approval instanceof Approval) {
            throw new SendRefused(__('The campaign was not sent.'), $refusals === [] ? [__('The campaign is not approved.')] : $refusals);
        }

        // Compile the record once and check that it is what was approved, so what is frozen is
        // exactly what the approval covers, even if something the compiler reads moved meanwhile
        $source = $this->compiler->read($campaign);
        $record = $this->record($campaign, strtolower((string) Str::ulid()), $source);
        if (! $approval->approves(self::recordHash($record))) {
            throw new SendRefused(__('The campaign was not sent.'), [__('The campaign changed after it was approved, so it needs approving again.')]);
        }

        // Freeze it, then use the approval up before queueing, so a second click cannot send it twice
        $blueprint = $campaign->blueprint();
        $this->store->freeze(
            $record,
            self::id($campaign),
            self::site($campaign),
            $userId,
            $approval->userId,
            self::storedValues($campaign),
            $blueprint instanceof Blueprint && is_string($template = $blueprint->handle()) ? $template : '',
            $source->blocks,
        );
        $this->store->decide(self::id($campaign), new Approval(ApprovalStatus::Sent, $approval->userId, $approval->at, $record->id, $approval->fingerprint));

        // A queue that refuses the job leaves nothing sent: mark the frozen send so, and give the
        // approval back. A scheduled send waits in the queue until its time, rather than in the
        // sending service, so it is checked again when it is due
        try {
            $job = dispatch(new DispatchCampaignSend($record->id));
            if ($record->sendAt instanceof DateTimeImmutable) {
                $job->delay($record->sendAt);
            }

            unset($job);
        } catch (Throwable $throwable) {
            // A queue that runs the job as it is queued throws the job's own failure here, once
            // the job has recorded it; only a send still frozen was never taken
            if (($this->store->outcome($record->id)['state'] ?? null) === 'frozen') {
                $this->store->notQueued($record->id, $throwable);
                $this->store->purgeRecipients($record->id, keepPasted: true);
                $this->store->decide(self::id($campaign), $approval);
            }

            throw $throwable;
        }

        return $record->id;
    }

    /**
     * The scheduled sends of a campaign that are still waiting for their time.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string> The sends' identifiers.
     */
    public function waitingSends(Entry $campaign): array
    {
        $id = self::id($campaign);

        return $id === '' ? [] : $this->store->waiting($id);
    }

    /**
     * Cancel a campaign's scheduled sends that are still waiting, and give back the approval the last one used.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $userId  The identifier of the user who cancels.
     *
     * @throws SendRefused When none is waiting, or one is being dispatched; any other is canceled all the same.
     */
    public function cancel(Entry $campaign, string $userId): void
    {
        // Hold the campaign, so a send cannot use an approval while one is given back
        $lock = Cache::lock('aether-email-builder:campaign-send:'.self::id($campaign), 120);
        if (! $lock->get()) {
            throw new SendRefused(__('The send was not canceled.'), [__('Another send of this campaign is in progress.')]);
        }

        try {
            $waiting = $this->waitingSends($campaign);
            if ($waiting === []) {
                throw new SendRefused(__('The send was not canceled.'), [__('The campaign has no scheduled send waiting.')]);
            }

            // Cancel each that can be, whatever becomes of another
            $canceled = array_filter($waiting, fn (string $sendId): bool => $this->cancelWaiting($campaign, $sendId, $userId));
            if (count($canceled) < count($waiting)) {
                throw new SendRefused(
                    $canceled === [] ? __('The send was not canceled.') : __('Not every scheduled send was canceled.'),
                    [$canceled === [] ? __('Its time has come, and it is being sent.') : __('The time of one has come, and it is being sent. The others are canceled.')],
                );
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Cancel one waiting send while its campaign is held.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $sendId  The send's identifier.
     * @param  string  $userId  The identifier of the user who cancels.
     * @return bool Whether it was canceled, rather than being dispatched already.
     */
    private function cancelWaiting(Entry $campaign, string $sendId, string $userId): bool
    {
        // Hold the send as its job does, so it is either canceled or dispatched, never both
        $lock = Cache::lock(DispatchCampaignSend::lockName($sendId), DispatchCampaignSend::CANCEL_SECONDS);
        if (! $lock->get()) {
            return false;
        }

        try {
            if (($this->store->outcome($sendId)['state'] ?? null) !== 'frozen') {
                return false;
            }

            // Drop its addresses first: without them it cannot go, and it can still be canceled again
            $this->store->purgeRecipients($sendId, keepPasted: true);
            $this->store->canceled($sendId, $userId);
        } finally {
            $lock->release();
        }

        // The send used its approval up; nothing went out, so an unchanged campaign keeps it
        $approval = $this->store->approval(self::id($campaign));
        if ($approval?->status === ApprovalStatus::Sent && $approval->reason === $sendId) {
            $this->store->decide(self::id($campaign), new Approval(ApprovalStatus::Approved, $approval->userId, $approval->at, '', $approval->fingerprint));
        }

        return true;
    }

    /**
     * The fingerprint of what an approval covers: exactly what a send would freeze now.
     *
     * That is the compiled message, the Sendy list IDs or the pasted recipients, the resolved
     * sender, the send time, the tracking, the title, the shared merge values and the host's fields
     * that {@see PreflightRules::covers()} names, so a change to any of them, in the campaign, the
     * list registry or the config, voids the approval. A campaign that cannot make a send
     * record yet has a fingerprint no send record can match.
     *
     * @param  Entry  $campaign  The campaign.
     */
    public function fingerprint(Entry $campaign): string
    {
        if ($this->incomplete($campaign) === []) {
            try {
                return self::recordHash($this->record($campaign, 'fingerprint'));
            } catch (InvalidArgumentException) {
                // Fall through: it does not compile, which preflight reports
            }
        }

        return hash('sha256', 'incomplete:'.self::id($campaign));
    }

    /**
     * The fingerprint of a send record: everything in it but its identifier.
     *
     * @param  SendRecord  $record  The record.
     */
    private static function recordHash(SendRecord $record): string
    {
        // A host that names no field adds nothing here, so its approvals read as they always did
        $fields = $record->fields === ['campaign' => [], 'lists' => []] ? [] : [$record->fields];

        return hash('sha256', json_encode([
            $record->title,
            [$record->message->subject, $record->message->preheader, $record->message->html->html, $record->message->text],
            $record->listIds,
            [$record->sender->name, $record->sender->email, $record->sender->replyTo],
            $record->sendAt?->format(DATE_ATOM),
            $record->tracking->value,
            $record->sharedValues,
            Recipient::hash($record->recipients),
            ...$fields,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The refusal of a user who wrote or edited the campaign, or none.
     *
     * Everyone who has ever saved the campaign is counted, not only its last editor, so a writer
     * cannot become eligible by letting someone else save after them.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $userId  The user's identifier.
     * @return list<string>
     */
    private function contributorRefusals(Entry $campaign, string $userId): array
    {
        $contributors = [...self::authors($campaign), ...$this->store->contributors(self::id($campaign))];

        return in_array($userId, $contributors, true) ? [__('You wrote or edited this campaign, so someone else must review it.')] : [];
    }

    /**
     * Each reason the campaign's sending fields cannot make a send record now.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string>
     */
    private function recordRefusals(Entry $campaign): array
    {
        $reasons = $this->incomplete($campaign);
        try {
            $sendAt = self::sendAt($campaign);
            if ($sendAt instanceof DateTimeImmutable && $sendAt <= new DateTimeImmutable) {
                $reasons[] = __('The send time has passed; pick a later one, or clear it to send now.');
            } elseif ($sendAt instanceof DateTimeImmutable && ! self::queueCanHold($sendAt, config('queue.default'))) {
                $reasons[] = __("This site's queue cannot hold a send until its time, so it would go at once; clear the send time, or ask for a queue that can.");
            }
        } catch (InvalidArgumentException) {
            // incomplete() has reported it
        }

        return $reasons;
    }

    /**
     * Whether the queue the send's job goes to can hold it until a time.
     *
     * The `sync`, `deferred` and `background` drivers run a job at once, `null` drops it, and SQS
     * holds one for 15 minutes at most, or not at all on a FIFO queue. A `failover` connection can when each it may use can.
     *
     * @param  DateTimeImmutable  $sendAt  When the send is due.
     * @param  mixed  $connection  The name of the queue connection.
     */
    private static function queueCanHold(DateTimeImmutable $sendAt, mixed $connection): bool
    {
        $settings = is_string($connection) ? config("queue.connections.{$connection}") : null;
        $settings = is_array($settings) ? $settings : [];

        $others = is_array($settings['connections'] ?? null) ? $settings['connections'] : [];

        return match ($settings['driver'] ?? null) {
            'sync', 'deferred', 'background', 'null', null => false,
            'failover' => $others !== [] && array_all($others, static fn (mixed $other): bool => $other !== $connection && self::queueCanHold($sendAt, $other)),
            'sqs' => (! is_string($settings['queue'] ?? null) || ! str_ends_with($settings['queue'], '.fifo')) && $sendAt->getTimestamp() - time() <= 900,
            default => true,
        };
    }

    /**
     * Each reason the campaign's sending fields cannot make a send record, apart from a passed send time.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string>
     */
    private function incomplete(Entry $campaign): array
    {
        $reasons = [];
        $ids = CampaignLists::namedBy($campaign);
        if (self::isOneOff($campaign)) {
            if ($ids !== []) {
                $reasons[] = __('A campaign sent to pasted addresses names no lists; clear the lists, or send it to lists.');
            }

            if ($this->recipients($campaign) === []) {
                $reasons[] = __('Paste the addresses to send to.');
            }

            $ids = [];
        } elseif ($ids === []) {
            $reasons[] = __('Pick at least one list to send to.');
        }

        foreach ($ids as $id) {
            $list = $this->lists->find($id);
            if (! $list instanceof CampaignList) {
                $reasons[] = __('A list the campaign names, :id, is not a published list in the registry.', ['id' => $id]);
            } elseif ($list->sendyListId === '') {
                $reasons[] = __('The list :list has no Sendy list ID.', ['list' => $list->title]);
            } elseif ($list->site !== self::site($campaign)) {
                $reasons[] = __("The list :list belongs to another site than the campaign's.", ['list' => $list->title]);
            }
        }

        $handle = $campaign->value('sender');
        if (! is_string($handle) || ! $this->senders->find($handle) instanceof Sender) {
            $reasons[] = __('Pick an approved sender.');
        }

        if ($campaign->value(self::REPLY_TO_AUTHOR_FIELD) === true && self::authorEmail($campaign) === null) {
            $reasons[] = __("Replies cannot go to the campaign's author, who has no valid email address; turn that off, or set the author.");
        }

        try {
            self::sendAt($campaign);
        } catch (InvalidArgumentException) {
            $reasons[] = __('The send time cannot be read; pick it again, or clear it to send now.');
        }

        // Per-recipient tracking ties opens and clicks to people, so it needs its recorded reason
        $justification = $campaign->value('tracking_justification');
        if (self::tracking($campaign) === Tracking::PerRecipient && (! is_string($justification) || trim($justification) === '')) {
            $reasons[] = __('Per-recipient tracking needs a recorded reason; give one, or choose aggregate-only tracking.');
        }

        return $reasons;
    }

    /**
     * The send record of a campaign whose sending fields are complete.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $id  The send's identifier.
     * @param  CampaignSource|null  $source  What to compile, when it has been read already.
     */
    private function record(Entry $campaign, string $id, ?CampaignSource $source = null): SendRecord
    {
        $sender = $this->sender($campaign) ?? throw new SendRefused(__('The campaign was not sent.'), [__('Pick an approved sender.')]);
        $oneOff = self::isOneOff($campaign);
        $title = $campaign->value('title');
        $site = Site::get(self::site($campaign));
        $siteName = $site instanceof SiteObject ? $site->name() : null;

        $message = $this->compiler->compileSource($source ?? $this->compiler->read($campaign));

        return new SendRecord(
            $id,
            is_string($title) && $title !== '' ? $title : self::id($campaign),
            $message,
            $oneOff ? [] : $this->sendyListIds($campaign),
            $sender,
            self::sendAt($campaign),
            self::tracking($campaign),
            is_string($siteName) ? ['site_name' => $siteName] : [],
            $oneOff ? $this->recipients($campaign) : [],
            self::site($campaign),
            $this->coveredFields($campaign),
        );
    }

    /**
     * The approved sender a campaign names, with replies to its author when it asks for that, or null.
     *
     * @param  Entry  $campaign  The campaign.
     */
    private function sender(Entry $campaign): ?Sender
    {
        $handle = $campaign->value('sender');
        $sender = $this->senders->find(is_string($handle) ? $handle : '');
        $authorEmail = $campaign->value(self::REPLY_TO_AUTHOR_FIELD) === true ? self::authorEmail($campaign) : null;

        return $sender instanceof Sender && $authorEmail !== null ? new Sender($sender->name, $sender->email, $authorEmail) : $sender;
    }

    /**
     * A campaign's values as they are stored, with those it inherits from its origin and collection.
     *
     * A computed field's stored value is kept rather than its result, which would be computed again.
     *
     * @param  Entry  $campaign  The campaign.
     * @return array<string, mixed>
     */
    private static function storedValues(Entry $campaign): array
    {
        $collection = $campaign->collection();
        $cascade = $collection instanceof EntryCollection ? $collection->cascade() : null;
        $origin = $campaign->origin();
        $data = $campaign->data();
        $values = [
            ...($cascade instanceof Collection ? $cascade->all() : []),
            ...($origin instanceof Entry ? self::storedValues($origin) : []),
            ...($data instanceof Collection ? $data->all() : []),
        ];

        return array_filter($values, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Whether each list field frozen with a send still has the value it was frozen with.
     *
     * @param  Entry  $campaign  The campaign, as it was frozen.
     * @param  array<string, array<string, mixed>>  $frozen  The frozen values, by list and then by field.
     */
    private function listFieldsHold(Entry $campaign, array $frozen): bool
    {
        $now = [];
        foreach ($this->listsOf($campaign) as $list) {
            foreach (array_keys($frozen[$list->id] ?? []) as $field) {
                $now[$list->id][$field] = $list->value($field);
            }
        }

        // The frozen values were read back from JSON, so compare both as JSON
        return json_encode($now, JSON_THROW_ON_ERROR) === json_encode($frozen, JSON_THROW_ON_ERROR);
    }

    /**
     * The registry lists a campaign names that are published, in its order.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<CampaignList>
     */
    private function listsOf(Entry $campaign): array
    {
        return array_values(array_filter(array_map($this->lists->find(...), CampaignLists::namedBy($campaign))));
    }

    /**
     * The Sendy list IDs a campaign goes to, once each.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string>
     */
    private function sendyListIds(Entry $campaign): array
    {
        return array_values(array_unique(array_map(static fn (CampaignList $list): string => $list->sendyListId, $this->listsOf($campaign))));
    }

    /**
     * The values of the host's fields an approval covers, on the campaign and on each of its lists.
     *
     * @param  Entry  $campaign  The campaign.
     * @return array{campaign: array<string, mixed>, lists: array<string, array<string, mixed>>}
     */
    private function coveredFields(Entry $campaign): array
    {
        $values = [];
        foreach ($this->rules->campaignFields() as $field) {
            $values[$field] = $campaign->value($field);
        }

        $lists = [];
        foreach ($this->rules->listFields() as $field) {
            foreach ($this->listsOf($campaign) as $list) {
                $lists[$list->id][$field] = $list->value($field);
            }
        }

        return ['campaign' => $values, 'lists' => $lists];
    }

    /**
     * The identifiers of the campaign's author and last editor, as the entry records them.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string>
     */
    private static function authors(Entry $campaign): array
    {
        $ids = [];
        foreach ([$campaign->value('author'), $campaign->get('updated_by')] as $value) {
            foreach (is_array($value) ? $value : [$value] as $id) {
                if (is_string($id) || is_int($id)) {
                    $ids[] = (string) $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The email address of the campaign's author, or null when it has none that is valid.
     *
     * @param  Entry  $campaign  The campaign.
     */
    private static function authorEmail(Entry $campaign): ?string
    {
        $author = $campaign->value('author');
        $id = is_array($author) ? ($author[0] ?? null) : $author;
        $user = is_string($id) || is_int($id) ? Users::find((string) $id) : null;
        $email = $user instanceof User ? $user->email() : null;

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    /**
     * A campaign's scheduled send time, or null to send once approved.
     *
     * Statamic saves a date field's value in the application's timezone and writes no offset, so
     * a stored text value is read in that timezone; one that names its own offset keeps it.
     *
     * @param  Entry  $campaign  The campaign.
     *
     * @throws InvalidArgumentException When it is set but cannot be read as a time, which must never become "send now".
     */
    private static function sendAt(Entry $campaign): ?DateTimeImmutable
    {
        $value = $campaign->value('send_at');
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('The send time is not a date.');
        }

        try {
            return new DateTimeImmutable($value, new DateTimeZone(config()->string('app.timezone')));
        } catch (Exception $exception) {
            throw new InvalidArgumentException('The send time is not a date.', previous: $exception);
        }
    }

    /**
     * A campaign's tracking, aggregate-only unless it says otherwise.
     *
     * @param  Entry  $campaign  The campaign.
     */
    private static function tracking(Entry $campaign): Tracking
    {
        $value = $campaign->value('tracking');

        return Tracking::tryFrom(is_string($value) ? $value : '') ?? Tracking::Aggregate;
    }

    /**
     * A campaign's identifier.
     *
     * @param  Entry  $campaign  The campaign.
     */
    private static function id(Entry $campaign): string
    {
        $id = $campaign->id();

        return is_string($id) ? $id : '';
    }

    /**
     * The handle of the site a campaign belongs to.
     *
     * @param  Entry  $campaign  The campaign.
     */
    private static function site(Entry $campaign): string
    {
        $site = $campaign->locale();

        return is_string($site) ? $site : '';
    }
}
