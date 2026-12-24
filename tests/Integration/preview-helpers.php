<?php

declare(strict_types=1);

use Statamic\Auth\File\User as UserObject;
use Statamic\Auth\PermissionCache;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\User;

/**
 * Helpers shared by the preview page's test files: a campaign built in memory, users, and the page's addresses.
 */

/**
 * A campaign entry built in memory and never saved, which the entry repository finds by its id.
 *
 * @param  array<string, mixed>  $data  The entry's data.
 * @param  string  $collection  The collection's handle.
 */
function previewEntry(array $data, string $collection = 'campaigns'): EntryObject
{
    $made = Collection::make($collection);
    Blink::put("collection-{$collection}", $made);

    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id('aeb-'.bin2hex(random_bytes(6)));
    $entry->collection($made);
    if ($collection === 'campaigns') {
        $entry->blueprint('newsletter');
    }

    $entry->data($data);
    Entry::partialMock()->shouldReceive('find')->with($entry->id())->andReturn($entry);

    return $entry;
}

/**
 * A campaign with a paragraph and a subject.
 *
 * @return array<string, mixed>
 */
function previewData(): array
{
    return ['title' => 'Spring', 'subject' => 'Spring news', 'preheader' => 'Clinic hours', 'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Saved paragraph']]]]];
}

/**
 * A user built in memory and never saved.
 *
 * @param  string  $id  The user's id.
 * @param  bool  $super  Whether the user is a super user, who may view every campaign.
 */
function previewUser(string $id, bool $super = false): UserObject
{
    $user = User::make();
    if (! $user instanceof UserObject) {
        throw new RuntimeException('Statamic made no user.');
    }

    $user->id($id);
    $user->email("{$id}@example.test");
    if ($super) {
        $user->makeSuper();
    }

    return $user;
}

/**
 * A user who is not a super user and holds only the given permissions.
 *
 * @param  string  $id  The user's id.
 * @param  list<string>  $permissions  The permissions, as a role would grant them.
 */
function previewUserWith(string $id, array $permissions): UserObject
{
    $user = previewUser($id);
    app(PermissionCache::class)->put($id, collect($permissions));

    return $user;
}

/**
 * Sign in a super user, who may view every campaign.
 */
function previewAsSuper(): void
{
    test()->actingAs(previewUser('aeb-super', true));
}

/**
 * The preview page's address for an entry.
 *
 * @param  EntryObject  $entry  The campaign entry.
 * @param  string  $suffix  The path after the page's own.
 */
function previewUrl(EntryObject $entry, string $suffix = ''): string
{
    $id = $entry->id();
    if (! is_string($id)) {
        throw new RuntimeException('The entry has no id.');
    }

    return previewRoute($id).$suffix;
}

/**
 * The preview page's address for an id.
 *
 * @param  string  $id  The entry id.
 */
function previewRoute(string $id): string
{
    $url = cp_route('aether-email-builder.preview', ['id' => $id]);
    if (! is_string($url)) {
        throw new RuntimeException('There is no preview route.');
    }

    return $url;
}
