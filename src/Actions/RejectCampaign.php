<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Actions;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendRefused;

/**
 * The entry action that rejects a campaign, with a reason its author reads.
 */
final class RejectCampaign extends CampaignAction
{
    /**
     * The icon beside the action's name.
     *
     * @var string
     */
    protected $icon = 'x';

    /**
     * The action's name in the Control Panel.
     */
    #[\Override]
    public static function title(): string
    {
        return __('Reject campaign');
    }

    /**
     * The permission a user needs to run it: the approval permission.
     */
    #[\Override]
    protected function permission(): string
    {
        return ApproveCampaign::PERMISSION;
    }

    /**
     * The form's one field: the reason.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\Override]
    protected function fieldItems(): array
    {
        return [
            'reason' => [
                'type' => 'textarea',
                'display' => __('Reason'),
                'instructions' => __('What needs to change before it can be approved.'),
                'validate' => ['required'],
            ],
        ];
    }

    /**
     * That a waiting send is canceled as well, or nothing when none waits.
     */
    #[\Override]
    public function warningText(): string
    {
        $campaign = $this->offeredOn();
        $waiting = $campaign instanceof Entry ? count(app(CampaignSending::class)->waitingSends($campaign)) : 0;

        return $waiting === 0 ? '' : trans_choice('This also cancels its scheduled send.|This also cancels its :count scheduled sends.', $waiting, ['count' => $waiting]);
    }

    /**
     * Reject the campaign.
     *
     * @param  Collection<int, Entry>  $items  The one campaign entry.
     * @param  array<string, mixed>  $values  The form's values: `reason`.
     * @return string The message the Control Panel shows.
     *
     * @throws \InvalidArgumentException When the reason is blank.
     * @throws SendRefused When the user has saved the campaign.
     */
    #[\Override]
    public function run($items, $values): string
    {
        $reason = $values['reason'] ?? null;
        $sends = app(CampaignSending::class)->reject(self::campaign($items), self::userId(), is_string($reason) ? $reason : '');

        return implode(' ', [
            __('Campaign rejected.'),
            ...($sends['canceled'] > 0 ? [trans_choice('Its waiting send was canceled.|Its :count waiting sends were canceled.', $sends['canceled'], ['count' => $sends['canceled']])] : []),
            ...($sends['started'] > 0 ? [__('A send of it had already started, so it may still go out.')] : []),
        ]);
    }
}
