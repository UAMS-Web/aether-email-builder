<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Actions;

use Illuminate\Support\Collection as Items;
use RuntimeException;
use Statamic\Actions\Action;
use Statamic\Auth\User;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\User as Users;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * An entry action on one campaign at a time that needs a permission of its own.
 */
abstract class CampaignAction extends Action
{
    /**
     * The permission a user needs to run it.
     */
    abstract protected function permission(): string;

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
     * Allow a user who may view the campaign and holds the permission, as a super user does.
     *
     * The entry must be a campaign: the run endpoint checks this, not the menu's visibleTo().
     *
     * @param  mixed  $user  The user.
     * @param  mixed  $item  The campaign entry.
     */
    #[\Override]
    public function authorize($user, $item): bool
    {
        return $user instanceof User && $this->visibleTo($item) && $user->can('view', $item) && ($user->isSuper() || $user->hasPermission($this->permission()));
    }

    /**
     * The one campaign the action runs on.
     *
     * @param  Items<int, Entry>  $items  The selected items.
     *
     * @throws RuntimeException When there is none.
     */
    protected static function campaign(Items $items): Entry
    {
        $entry = $items->first();
        if (! $entry instanceof Entry) {
            throw new RuntimeException(__('There is no campaign to act on.'));
        }

        return $entry;
    }

    /**
     * The signed-in user's identifier.
     *
     * @throws RuntimeException When nobody is signed in.
     */
    protected static function userId(): string
    {
        return self::currentUserId() ?? throw new RuntimeException(__('Sign in to act on a campaign.'));
    }

    /**
     * The signed-in user's identifier, or null when nobody is signed in.
     */
    protected static function currentUserId(): ?string
    {
        $user = Users::current();
        $id = $user instanceof User ? $user->getAuthIdentifier() : null;

        if (is_int($id)) {
            return (string) $id;
        }

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * The campaign the action is offered on, when the Control Panel has set it.
     */
    protected function offeredOn(): ?Entry
    {
        $entry = $this->items instanceof Items ? $this->items->first() : null;

        return $entry instanceof Entry ? $entry : null;
    }
}
