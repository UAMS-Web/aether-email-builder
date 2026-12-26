<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Sending;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Statamic\Auth\User;
use Statamic\Entries\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User as Users;
use Statamic\Sites\Site as SiteObject;
use Throwable;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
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

/**
 * Approves, rejects and sends a campaign.
 *
 * An approval is of the send record the campaign would make as it stood, held as a fingerprint:
 * any change to what would be sent voids it. Nobody who has saved a campaign approves or rejects
 * it, and nothing with a preflight blocker is approved or sent. Sending
 * freezes the compiled message onto a send record and queues its dispatch; the approval is then
 * used up, so a second send needs a second approval.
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
     * The service.
     *
     * @param  CampaignCompiler  $compiler  Compiles a campaign.
     * @param  CampaignPreflight  $preflight  Checks a campaign.
     * @param  CampaignLists  $lists  The list registry.
     * @param  Senders  $senders  The approved senders.
     * @param  SendStore  $store  Where approvals and sends are kept.
     */
    public function __construct(
        private CampaignCompiler $compiler,
        private CampaignPreflight $preflight,
        private CampaignLists $lists,
        private Senders $senders,
        private SendStore $store,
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
     * Reject a campaign, with a reason.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $userId  The reviewer's identifier.
     * @param  string  $reason  Why.
     *
     * @throws InvalidArgumentException When the reason is blank.
     * @throws SendRefused When the reviewer wrote or edited it.
     */
    public function reject(Entry $campaign, string $userId, string $reason): void
    {
        $refusals = $this->contributorRefusals($campaign, $userId);
        if ($refusals !== []) {
            throw new SendRefused(__('The campaign was not rejected.'), $refusals);
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException(__('Say why the campaign is rejected.'));
        }

        $this->store->decide(self::id($campaign), new Approval(ApprovalStatus::Rejected, $userId, new DateTimeImmutable, $reason, $this->fingerprint($campaign)));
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
        $record = $this->record($campaign, strtolower((string) Str::ulid()));
        if (! $approval->approves(self::recordHash($record))) {
            throw new SendRefused(__('The campaign was not sent.'), [__('The campaign changed after it was approved, so it needs approving again.')]);
        }

        // Freeze it, then use the approval up before queueing, so a second click cannot send it twice
        $this->store->freeze($record, self::id($campaign), self::site($campaign), $userId, $approval->userId);
        $this->store->decide(self::id($campaign), new Approval(ApprovalStatus::Sent, $approval->userId, $approval->at, $record->id, $approval->fingerprint));

        // A queue that refuses the job leaves nothing sent: mark the frozen send so, and give the
        // approval back. Sendy schedules a list send itself; the mailer sends at once, so a
        // scheduled one-off waits in the queue until its time
        try {
            $job = dispatch(new DispatchCampaignSend($record->id));
            if ($record->isOneOff() && $record->sendAt instanceof DateTimeImmutable) {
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
     * The fingerprint of what an approval covers: exactly what a send would freeze now.
     *
     * That is the compiled message, the Sendy list IDs or the pasted recipients, the resolved
     * sender, the send time, the tracking, the title and the shared merge values, so a change to any of them, in the campaign,
     * the list registry or the config, voids the approval. A campaign that cannot make a send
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
        return hash('sha256', json_encode([
            $record->title,
            [$record->message->subject, $record->message->preheader, $record->message->html->html, $record->message->text],
            $record->listIds,
            [$record->sender->name, $record->sender->email, $record->sender->replyTo],
            $record->sendAt?->format(DATE_ATOM),
            $record->tracking->value,
            $record->sharedValues,
            Recipient::hash($record->recipients),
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
     * Each reason the campaign's sending fields cannot make a send record, apart from the time.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string>
     */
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
            } elseif ($sendAt instanceof DateTimeImmutable && self::isOneOff($campaign) && ! self::queueCanHold($sendAt)) {
                $reasons[] = __("This site's queue cannot hold a send until its time, so a campaign sent to pasted addresses would go at once; clear the send time, or ask for a queue that can.");
            }
        } catch (InvalidArgumentException) {
            // incomplete() has reported it
        }

        return $reasons;
    }

    /**
     * Whether the queue the send's job goes to can hold it until a time.
     *
     * The `sync` driver runs a job as it is queued, and SQS holds one for 15 minutes at most.
     *
     * @param  DateTimeImmutable  $sendAt  When the send is due.
     */
    private static function queueCanHold(DateTimeImmutable $sendAt): bool
    {
        $connection = config('queue.default');
        $driver = is_string($connection) ? config("queue.connections.{$connection}.driver") : null;

        return match ($driver) {
            'sync', null => false,
            'sqs' => $sendAt->getTimestamp() - time() <= 900,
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
     */
    private function record(Entry $campaign, string $id): SendRecord
    {
        $listIds = [];
        foreach (CampaignLists::namedBy($campaign) as $listId) {
            $list = $this->lists->find($listId);
            if ($list instanceof CampaignList) {
                $listIds[] = $list->sendyListId;
            }
        }

        $handle = $campaign->value('sender');
        $sender = $this->senders->find(is_string($handle) ? $handle : '') ?? throw new SendRefused(__('The campaign was not sent.'), [__('Pick an approved sender.')]);
        $authorEmail = $campaign->value(self::REPLY_TO_AUTHOR_FIELD) === true ? self::authorEmail($campaign) : null;
        if ($authorEmail !== null) {
            $sender = new Sender($sender->name, $sender->email, $authorEmail);
        }

        $oneOff = self::isOneOff($campaign);
        $title = $campaign->value('title');
        $site = Site::get(self::site($campaign));
        $siteName = $site instanceof SiteObject ? $site->name() : null;

        $message = $this->compiler->compile($campaign);

        return new SendRecord(
            $id,
            is_string($title) && $title !== '' ? $title : self::id($campaign),
            $message,
            $oneOff ? [] : array_values(array_unique($listIds)),
            $sender,
            self::sendAt($campaign),
            self::tracking($campaign),
            is_string($siteName) ? ['site_name' => $siteName] : [],
            $oneOff ? $this->recipients($campaign) : [],
            self::site($campaign),
        );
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
     * Statamic stores a date field's value in UTC, so a stored text value is read as UTC.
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
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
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
