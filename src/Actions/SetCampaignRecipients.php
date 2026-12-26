<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Actions;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use Statamic\Auth\User;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Recipient;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;

/**
 * The entry action that keeps the addresses a one-off campaign goes to.
 *
 * The addresses are pasted into its dialog and kept in the send store, not on the campaign, so
 * they never reach the campaign's files. It is offered on a campaign sent to pasted addresses,
 * to anyone who may edit it; pasting counts as editing, so that person cannot approve it.
 */
final class SetCampaignRecipients extends CampaignAction
{
    /**
     * The icon beside the action's name.
     *
     * @var string
     */
    protected $icon = 'users';

    /**
     * The action's name in the Control Panel.
     */
    #[\Override]
    public static function title(): string
    {
        return __('Recipients');
    }

    /**
     * The permission this action would need; it asks for edit access to the campaign instead.
     */
    #[\Override]
    protected function permission(): string
    {
        return 'edit';
    }

    /**
     * Offer it on a campaign sent to pasted addresses.
     *
     * @param  mixed  $item  The item the action may be offered on.
     */
    #[\Override]
    public function visibleTo($item): bool
    {
        return parent::visibleTo($item) && $item instanceof Entry && CampaignSending::isOneOff($item);
    }

    /**
     * Allow a user who may edit the campaign.
     *
     * @param  mixed  $user  The user.
     * @param  mixed  $item  The campaign entry.
     */
    #[\Override]
    public function authorize($user, $item): bool
    {
        return $user instanceof User && $this->visibleTo($item) && $user->can('edit', $item);
    }

    /**
     * The button that keeps them.
     */
    #[\Override]
    public function buttonText(): string
    {
        return __('Keep recipients');
    }

    /**
     * What keeping them does.
     */
    #[\Override]
    public function warningText(): string
    {
        return __('The addresses are kept apart from the campaign until it is sent, then only their count remains. Changing them means the campaign needs approving again.');
    }

    /**
     * The field the addresses are pasted into, holding the ones kept now.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\Override]
    protected function fieldItems(): array
    {
        $campaign = $this->offeredOn();
        $kept = $campaign instanceof Entry ? app(CampaignSending::class)->recipients($campaign) : [];

        return [
            'recipients' => [
                'type' => 'textarea',
                'display' => __('Send to'),
                'instructions' => __('Paste the addresses, one per line or separated by commas or semicolons, each an address or `Name <address>`. Leave it empty to remove them.'),
                'default' => implode("\n", array_map(static fn (Recipient $recipient): string => $recipient->name === '' ? $recipient->email : "{$recipient->name} <{$recipient->email}>", $kept)),
            ],
        ];
    }

    /**
     * Keep the pasted addresses.
     *
     * @param  Collection<int, Entry>  $items  The one campaign entry.
     * @param  array<string, mixed>  $values  The form's values: the pasted addresses.
     * @return string The message the Control Panel shows.
     *
     * @throws InvalidArgumentException Naming each pasted entry that is not an address.
     */
    #[\Override]
    public function run($items, $values): string
    {
        $pasted = $values['recipients'] ?? '';
        $count = app(CampaignSending::class)->setRecipients(self::campaign($items), is_string($pasted) ? $pasted : '', self::userId());

        return $count === 0
            ? __('The recipients were removed.')
            : trans_choice('Kept :count recipient.|Kept :count recipients.', $count, ['count' => $count]);
    }
}
