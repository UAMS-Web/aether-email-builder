<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Actions;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendRefused;

/**
 * The entry action that approves a campaign as it stands, for someone who has never saved it.
 */
final class ApproveCampaign extends CampaignAction
{
    /**
     * The permission a user needs to approve or reject a campaign.
     */
    public const string PERMISSION = 'approve campaigns';

    /**
     * The icon beside the action's name.
     *
     * @var string
     */
    protected $icon = 'checkmark';

    /**
     * The action's name in the Control Panel.
     */
    #[\Override]
    public static function title(): string
    {
        return __('Approve campaign');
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
     * What approving covers, and each reason it would be refused now.
     */
    #[\Override]
    public function warningText(): string
    {
        $campaign = $this->offeredOn();
        $userId = self::currentUserId();
        $refusals = $campaign instanceof Entry && $userId !== null ? app(CampaignSending::class)->approvalRefusals($campaign, $userId) : [];

        return $refusals === []
            ? __('This approves the campaign as it stands; any later change to its content or sending fields needs approving again.')
            : __('This campaign cannot be approved yet:').' '.implode(' ', $refusals);
    }

    /**
     * Approve the campaign.
     *
     * @param  Collection<int, Entry>  $items  The one campaign entry.
     * @param  array<string, mixed>  $values  The form's values: none.
     * @return string The message the Control Panel shows.
     *
     * @throws SendRefused When the user has saved it, its sending fields are incomplete, or it has a preflight blocker.
     */
    #[\Override]
    public function run($items, $values): string
    {
        app(CampaignSending::class)->approve(self::campaign($items), self::userId());

        return __('Campaign approved.');
    }
}
