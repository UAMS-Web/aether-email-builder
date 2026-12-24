<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Actions;

use Illuminate\Support\Collection as Items;
use Statamic\Actions\Action;
use Statamic\Auth\User;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * The entry action that opens a campaign's preview page in the Control Panel.
 *
 * It is offered on one campaign at a time, to a user who may view it, and runs
 * nothing: it only sends the user to the page.
 */
final class PreviewCampaign extends Action
{
    /**
     * Run without asking for confirmation, as it changes nothing.
     *
     * @var bool
     */
    protected $confirm = false;

    /**
     * The icon beside the action's name.
     *
     * @var string
     */
    protected $icon = 'eye';

    /**
     * The action's name in the Control Panel.
     */
    #[\Override]
    public static function title(): string
    {
        return __('Preview email');
    }

    /**
     * Offer the action on an entry of the campaign collection.
     *
     * @param  mixed  $item  The item the action may be offered on.
     */
    #[\Override]
    public function visibleTo($item): bool
    {
        $collection = $item instanceof Entry ? $item->collection() : null;

        return $collection instanceof Collection && $collection->handle() === ServiceProvider::campaignCollection();
    }

    /**
     * Offer it on one campaign at a time only.
     *
     * @param  mixed  $items  The items selected together.
     */
    #[\Override]
    public function visibleToBulk($items): bool
    {
        return false;
    }

    /**
     * Allow a user who may view the campaign.
     *
     * @param  mixed  $user  The user.
     * @param  mixed  $item  The campaign entry.
     */
    #[\Override]
    public function authorize($user, $item): bool
    {
        return $user instanceof User && $item instanceof Entry && $user->can('view', $item);
    }

    /**
     * Load the preview page in full, as it is a Blade page and not an Inertia one, so it is built once.
     */
    #[\Override]
    public function triggersFullPageRefresh(): bool
    {
        return true;
    }

    /**
     * Send the user to the campaign's preview page.
     *
     * @param  Items<int, Entry>  $items  The one campaign entry.
     * @param  array<string, mixed>  $values  The action's field values, of which it has none.
     * @return string|false The page's address, or false when there is no entry.
     */
    #[\Override]
    public function redirect($items, $values): string|false
    {
        $entry = $items->first();
        $url = $entry instanceof Entry ? cp_route('aether-email-builder.preview', ['id' => $entry->id()]) : null;

        return is_string($url) ? $url : false;
    }
}
