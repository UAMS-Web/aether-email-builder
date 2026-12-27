<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Actions;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendRefused;

/**
 * The entry action that cancels a campaign's scheduled send before its time.
 *
 * It is offered only while the campaign has a send waiting. The approval the send used is given
 * back, so an unchanged campaign can be sent again without a new one.
 */
final class CancelScheduledSend extends CampaignAction
{
    /**
     * The icon beside the action's name.
     *
     * @var string
     */
    protected $icon = 'calendar';

    /**
     * The action's name in the Control Panel.
     */
    #[\Override]
    public static function title(): string
    {
        return __('Cancel scheduled send');
    }

    /**
     * The permission a user needs to run it: the send permission.
     */
    #[\Override]
    protected function permission(): string
    {
        return SendCampaign::PERMISSION;
    }

    /**
     * Offer the action on a campaign with a send waiting for its time.
     *
     * @param  mixed  $item  The item the action may be offered on.
     */
    #[\Override]
    public function visibleTo($item): bool
    {
        return parent::visibleTo($item) && $item instanceof Entry && app(CampaignSending::class)->waitingSends($item) !== [];
    }

    /**
     * The button that cancels it, worded apart from the dialog's own Cancel.
     */
    #[\Override]
    public function buttonText(): string
    {
        return __('Cancel the send');
    }

    /**
     * What canceling does.
     */
    #[\Override]
    public function confirmationText(): string
    {
        return __('The scheduled send will not go out. The campaign can be sent again without a new approval if it has not changed.');
    }

    /**
     * Cancel the scheduled send.
     *
     * @param  Collection<int, Entry>  $items  The one campaign entry.
     * @param  array<string, mixed>  $values  The form's values: none.
     * @return string The message the Control Panel shows.
     *
     * @throws SendRefused When no send is waiting, or it is already being dispatched.
     */
    #[\Override]
    public function run($items, $values): string
    {
        app(CampaignSending::class)->cancel(self::campaign($items), self::userId());

        return __('Scheduled send canceled.');
    }
}
