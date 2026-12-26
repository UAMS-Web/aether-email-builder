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
use Statamic\Entries\Entry;
use Statamic\Facades\Site;
use Statamic\Sites\Site as SiteObject;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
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
 * An approval is of the campaign as it stood: its compiled message, lists, sender, send time
 * and tracking, held as a fingerprint. Any change to those voids it. Nobody approves a campaign
 * they wrote or last edited, and nothing with a preflight blocker is approved or sent. Sending
 * freezes the compiled message onto a send record and queues its dispatch; the approval is then
 * used up, so a second send needs a second approval.
 */
final readonly class CampaignSending
{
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
        $reasons = [];
        if (in_array($userId, self::authors($campaign), true)) {
            $reasons[] = __('You wrote or last edited this campaign, so someone else must approve it.');
        }

        return [...$reasons, ...$this->blockers($campaign)];
    }

    /**
     * Approve a campaign as it stands.
     *
     * @param  Entry  $campaign  The campaign.
     * @param  string  $userId  The approver's identifier.
     *
     * @throws SendRefused When the approver wrote or last edited it, or it has a preflight blocker.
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
     */
    public function reject(Entry $campaign, string $userId, string $reason): void
    {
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

        // Freeze the message as approved, then use the approval up before queueing, so a second
        // click cannot send it twice
        $record = $this->record($campaign, strtolower((string) Str::ulid()));
        $this->store->freeze($record, self::id($campaign), self::site($campaign), $userId, $approval->userId);
        $this->store->decide(self::id($campaign), new Approval(ApprovalStatus::Sent, $approval->userId, $approval->at, $record->id, $approval->fingerprint));
        dispatch(new DispatchCampaignSend($record->id));

        return $record->id;
    }

    /**
     * The fingerprint of what an approval covers: the compiled message and the sending fields.
     *
     * @param  Entry  $campaign  The campaign.
     */
    public function fingerprint(Entry $campaign): string
    {
        try {
            $message = $this->compiler->compile($campaign);
            $content = [$message->subject, $message->preheader, $message->html->html, $message->text];
        } catch (InvalidArgumentException $invalidArgumentException) {
            $content = ['uncompilable', $invalidArgumentException->getMessage()];
        }

        try {
            $sendAt = self::sendAt($campaign)?->format(DATE_ATOM);
        } catch (InvalidArgumentException) {
            $sendAt = 'unreadable';
        }

        return hash('sha256', json_encode([
            $content,
            CampaignLists::namedBy($campaign),
            $campaign->value('sender'),
            $sendAt,
            self::tracking($campaign)->value,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Each reason the campaign's sending fields cannot make a send record.
     *
     * @param  Entry  $campaign  The campaign.
     * @return list<string>
     */
    private function recordRefusals(Entry $campaign): array
    {
        $reasons = [];
        $ids = CampaignLists::namedBy($campaign);
        if ($ids === []) {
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

        try {
            $sendAt = self::sendAt($campaign);
            if ($sendAt instanceof DateTimeImmutable && $sendAt <= new DateTimeImmutable) {
                $reasons[] = __('The send time has passed; pick a later one, or clear it to send now.');
            }
        } catch (InvalidArgumentException) {
            $reasons[] = __('The send time cannot be read; pick it again, or clear it to send now.');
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
        $title = $campaign->value('title');
        $site = Site::get(self::site($campaign));
        $siteName = $site instanceof SiteObject ? $site->name() : null;

        $message = $this->compiler->compile($campaign);

        return new SendRecord(
            $id,
            is_string($title) && $title !== '' ? $title : self::id($campaign),
            $message,
            array_values(array_unique($listIds)),
            $sender,
            self::sendAt($campaign),
            self::tracking($campaign),
            is_string($siteName) ? ['site_name' => $siteName] : [],
        );
    }

    /**
     * The identifiers of the users who wrote or last edited a campaign.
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
