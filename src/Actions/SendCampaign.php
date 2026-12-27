<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Actions;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendRefused;

/**
 * The entry action that sends an approved campaign to its lists, or a one-off to its pasted addresses.
 *
 * It freezes the campaign as approved and queues its dispatch. It refuses while the campaign is
 * not approved as it stands, its sending fields are incomplete, or it has a preflight blocker,
 * and its dialog lists each reason, a blocker with its rule and authority.
 */
final class SendCampaign extends CampaignAction
{
    /**
     * The permission a user needs to send a campaign.
     */
    public const string PERMISSION = 'send campaigns';

    /**
     * The icon beside the action's name.
     *
     * @var string
     */
    protected $icon = 'mail-check';

    /**
     * Mark it as an action that cannot be undone.
     *
     * @var bool
     */
    protected $dangerous = true;

    /**
     * The action's name in the Control Panel.
     */
    #[\Override]
    public static function title(): string
    {
        return __('Send campaign');
    }

    /**
     * The permission a user needs to run it.
     */
    #[\Override]
    protected function permission(): string
    {
        return self::PERMISSION;
    }

    /**
     * The button that sends it.
     */
    #[\Override]
    public function buttonText(): string
    {
        return __('Send');
    }

    /**
     * Whether an earlier send still waits, then each reason it cannot be sent now, or what sending does.
     */
    #[\Override]
    public function warningText(): string
    {
        $campaign = $this->offeredOn();
        $waiting = $campaign instanceof Entry ? count(app(CampaignSending::class)->waitingSends($campaign)) : 0;

        return $waiting === 0
            ? $this->sendText($campaign)
            : trans_choice('An earlier send of this campaign is still waiting for its time, and it will go out as well. To replace it, run Cancel scheduled send first.|:count earlier sends of this campaign are still waiting for their time, and they will go out as well. To replace them, run Cancel scheduled send first.', $waiting, ['count' => $waiting]).' '.$this->sendText($campaign);
    }

    /**
     * Each reason a campaign cannot be sent now, or what sending it does.
     *
     * @param  Entry|null  $campaign  The campaign, or null when the action is offered on none.
     */
    private function sendText(?Entry $campaign): string
    {
        $refusals = $campaign instanceof Entry ? app(CampaignSending::class)->sendRefusals($campaign) : [];

        if ($refusals === [] && $campaign instanceof Entry && CampaignSending::isScheduled($campaign)) {
            return __('This holds the campaign, as approved, until its send time. It is checked again then, and is not sent if a rule blocks it. It can be canceled until then.');
        }

        return $refusals === []
            ? ($campaign instanceof Entry && CampaignSending::isOneOff($campaign)
                ? __("This sends the campaign, as approved, to its :count pasted addresses, leaving out anyone who opted out of the site's email. It cannot be undone.", ['count' => count(app(CampaignSending::class)->recipients($campaign))])
                : __('This sends the campaign, as approved, to its lists. It cannot be undone.'))
            : __('This campaign cannot be sent yet:').' '.implode(' ', $refusals);
    }

    /**
     * Send the campaign.
     *
     * @param  Collection<int, Entry>  $items  The one campaign entry.
     * @param  array<string, mixed>  $values  The form's values: none.
     * @return string The message the Control Panel shows.
     *
     * @throws SendRefused When it is not approved as it stands, its sending fields are incomplete, or it has a preflight blocker.
     */
    #[\Override]
    public function run($items, $values): string
    {
        $id = app(CampaignSending::class)->send(self::campaign($items), self::userId());

        return __('Campaign queued to send as send :id.', ['id' => $id]);
    }
}
