<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Psr\Log\NullLogger;
use Statamic\Auth\File\User as UserObject;
use Statamic\Auth\PermissionCache;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendRecord;
use UAMSWeb\Aether\EmailBuilder\Dns\DnsResolver;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendRefused;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Tests\Support\TemporaryPaths;

/**
 * Helpers shared by the campaign sending test files: the setup, a campaign and its list built in memory, users, and the sending service.
 */

/**
 * A disk of its own for one test, so parallel workers never share a send.
 */
function sendingDisk(): Filesystem
{
    return Storage::build(['driver' => 'local', 'root' => TemporaryPaths::make('aeb-sends')]);
}

/**
 * A published list registry entry of the default site, which `Entry::find()` returns.
 *
 * @param  string  $id  The entry's identifier.
 * @param  string  $sendyId  The list's Sendy identifier.
 */
function sendingList(string $id, string $sendyId = 'sendy-news'): EntryObject
{
    $lists = Collection::make('campaign_lists');
    Blink::put('collection-campaign_lists', $lists);
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id($id);
    $entry->collection($lists);
    $entry->data(['title' => 'Monthly news', 'sendy_list_id' => $sendyId]);
    Entry::partialMock()->shouldReceive('find')->with($id)->andReturn($entry);

    return $entry;
}

/**
 * A campaign ready to approve and send, written by `aeb-author`, built in memory and never saved.
 *
 * @param  array<string, mixed>  $data  Data to set over the ready campaign's.
 */
function sendingCampaign(array $data = []): EntryObject
{
    $campaigns = Collection::make('campaigns');
    Blink::put('collection-campaigns', $campaigns);
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    sendingList('aeb-list-news');
    $entry->id('aeb-campaign-'.bin2hex(random_bytes(4)));
    $entry->collection($campaigns);
    $entry->blueprint('newsletter');
    $entry->data([
        'title' => 'Spring',
        'subject' => 'Spring news',
        'preheader' => 'Clinic hours',
        'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Saved paragraph']]]],
        'author' => 'aeb-author',
        'lists' => ['aeb-list-news'],
        'sender' => 'news',
        'tracking' => 'aggregate',
        ...$data,
    ]);
    Entry::partialMock()->shouldReceive('find')->with($entry->id())->andReturn($entry);

    return $entry;
}

/**
 * The sending service, over a store of its own.
 */
function sending(): CampaignSending
{
    return app(CampaignSending::class);
}

/**
 * The refusal a call throws, failing when it throws none.
 *
 * @param  Closure(): mixed  $call  The call.
 */
function sendRefusal(Closure $call): SendRefused
{
    try {
        $call();
    } catch (SendRefused $sendRefused) {
        return $sendRefused;
    }

    throw new RuntimeException('Nothing was refused.');
}

/**
 * The frozen send a store holds, failing when it holds none.
 *
 * @param  string  $id  The send's identifier.
 */
function frozenSend(string $id): SendRecord
{
    return app(SendStore::class)->record($id) ?? throw new RuntimeException("There is no frozen send '{$id}'.");
}

/**
 * A campaign's identifier.
 *
 * @param  EntryObject  $campaign  The campaign.
 */
function campaignKey(EntryObject $campaign): string
{
    $id = $campaign->id();

    return is_string($id) ? $id : throw new RuntimeException('The campaign has no identifier.');
}

/**
 * A user built in memory and never saved, holding only the given permissions.
 *
 * @param  string  $id  The user's id.
 * @param  list<string>  $permissions  The permissions, as a role would grant them.
 */
function sendingUser(string $id, array $permissions): UserObject
{
    $user = User::make();
    if (! $user instanceof UserObject) {
        throw new RuntimeException('Statamic made no user.');
    }

    $user->id($id);
    $user->email("{$id}@example.test");

    app(PermissionCache::class)->put($id, collect($permissions));

    return $user;
}

/**
 * Give a test a sender whose domain passes authentication without DNS, a send store of its own, and a dispatcher that only logs.
 */
function sendingConfigure(): void
{
    config([
        'aether-email-builder.brand.default.postal_address' => "100 Main Street\nSpringfield, AR 72000",
        'aether-email-builder.sending.senders' => ['news' => ['name' => 'UAMS News', 'email' => 'news@example.org']],
    ]);
    app()->forgetInstance(Senders::class);
    app()->instance(SendStore::class, new SendStore(sendingDisk()));

    // Let the sender's domain pass the sender authentication rule without DNS
    config(['aether-email-builder.sending.dkim_selectors' => ['example.org' => ['s1']]]);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function txt(string $host): array
        {
            return match ($host) {
                'example.org' => ['v=spf1 ~all'],
                '_dmarc.example.org' => ['v=DMARC1; p=none'],
                's1._domainkey.example.org' => ['v=DKIM1; p=MIGf'],
                default => [],
            };
        }
    });
    app()->instance(CampaignDispatcher::class, new LogDispatcher(new NullLogger));
}
