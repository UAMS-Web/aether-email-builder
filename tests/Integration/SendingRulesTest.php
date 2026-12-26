<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dns\DnsResolver;
use UAMSWeb\Aether\EmailBuilder\Dns\SystemDnsResolver;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;
use UAMSWeb\Aether\EmailBuilder\Preflight\Rules\ComplaintRate;
use UAMSWeb\Aether\EmailBuilder\Preflight\Rules\GenericRules;
use UAMSWeb\Aether\EmailBuilder\Preflight\Rules\SenderAuthentication;

/**
 * A campaign is blocked while its sender's domain lacks SPF, DKIM or DMARC, and while a list it
 * goes to had a complaint rate over the limit that nobody has reviewed.
 *
 * @command  vendor/bin/pest tests/Integration/SendingRulesTest.php
 */

/**
 * A DNS resolver that answers from a table, counting each lookup.
 */
final class TableDnsResolver implements DnsResolver
{
    /**
     * Each host looked up, in order.
     *
     * @var list<string>
     */
    public array $lookups = [];

    /**
     * The resolver.
     *
     * @param  array<string, list<string>|RuntimeException>  $records  The TXT records of each host, or the failure of its lookup.
     */
    public function __construct(public array $records) {}

    /**
     * {@inheritDoc}
     */
    public function txt(string $host): array
    {
        $this->lookups[] = $host;
        $answer = $this->records[$host] ?? [];
        if ($answer instanceof RuntimeException) {
            throw $answer;
        }

        return $answer;
    }
}

/**
 * The DNS of a domain that passes: SPF, DMARC and a DKIM key at selector `s1`.
 *
 * @return array<string, list<string>>
 */
function passingDns(): array
{
    return [
        'example.org' => ['google-site-verification=abc', 'v=spf1 include:_spf.example.org ~all'],
        '_dmarc.example.org' => ['v=DMARC1; p=quarantine'],
        's1._domainkey.example.org' => ['v=DKIM1; k=rsa; p=MIGf'],
    ];
}

/**
 * Answer DNS from a table for the rest of the test.
 *
 * @param  array<string, list<string>|RuntimeException>  $records  The TXT records of each host, or the failure of its lookup.
 */
function useDns(array $records): TableDnsResolver
{
    $resolver = new TableDnsResolver($records);
    app()->instance(DnsResolver::class, $resolver);

    return $resolver;
}

/**
 * A published list registry entry, which `Entry::find()` returns.
 *
 * @param  string  $id  The entry's identifier.
 * @param  array<string, mixed>  $data  Its data over a name and a Sendy list ID.
 */
function rulesList(string $id, array $data = []): EntryObject
{
    $lists = Collection::make('campaign_lists');
    Blink::put('collection-campaign_lists', $lists);
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id($id);
    $entry->collection($lists);
    $entry->data(['title' => 'Monthly news', 'sendy_list_id' => 'sendy-news', ...$data]);
    Entry::partialMock()->shouldReceive('find')->with($id)->andReturn($entry);

    return $entry;
}

/**
 * A campaign that compiles, with a sender and a list.
 *
 * @param  array<string, mixed>  $data  Data to set over the campaign's.
 */
function rulesCampaign(array $data = []): EntryObject
{
    $campaigns = Collection::make('campaigns');
    Blink::put('collection-campaigns', $campaigns);
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id('aeb-rules-'.bin2hex(random_bytes(4)));
    $entry->collection($campaigns);
    $entry->blueprint('newsletter');
    $entry->data([
        'title' => 'Spring',
        'subject' => 'Spring news',
        'preheader' => 'Clinic hours',
        'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Saved paragraph']]]],
        'sender' => 'news',
        ...$data,
    ]);

    return $entry;
}

/**
 * The messages of one rule's findings for a campaign.
 *
 * @param  EntryObject  $campaign  The campaign.
 * @param  string  $rule  The rule's identifier.
 * @return list<string>
 */
function ruleMessages(EntryObject $campaign, string $rule): array
{
    $findings = array_filter(app(CampaignPreflight::class)->check($campaign)->findings, static fn (Finding $finding): bool => $finding->rule === $rule);

    return array_values(array_map(static fn (Finding $finding): string => $finding->message, $findings));
}

beforeEach(function (): void {
    config([
        'aether-email-builder.brand.default.postal_address' => "100 Main Street\nSpringfield, AR 72000",
        'aether-email-builder.sending.senders' => ['news' => ['name' => 'UAMS News', 'email' => 'news@Example.org']],
        'aether-email-builder.sending.dkim_selectors' => ['example.org' => ['s1']],
    ]);
    app()->forgetInstance(Senders::class);
});

it('passes a sender whose domain publishes SPF, DMARC and a DKIM key at each configured selector', function (): void {
    useDns(passingDns());

    expect(ruleMessages(rulesCampaign(), SenderAuthentication::ID))->toBe([]);
});

it('blocks a sender whose domain lacks a record, naming it, and clears once it is published', function (string $host, string $message): void {
    $records = passingDns();
    unset($records[$host]);
    $resolver = useDns($records);
    $campaign = rulesCampaign();

    expect(ruleMessages($campaign, SenderAuthentication::ID))->toBe([$message])
        ->and(app(CampaignPreflight::class)->check($campaign)->passes())->toBeFalse();

    Cache::flush();
    $resolver->records = passingDns();
    expect(ruleMessages($campaign, SenderAuthentication::ID))->toBe([]);
})->with([
    'SPF' => ['example.org', "The sender's domain, example.org, publishes no SPF record. Ask whoever runs its DNS to add one that includes the sending service."],
    'DMARC' => ['_dmarc.example.org', "The sender's domain, example.org, publishes no DMARC record at _dmarc.example.org. Ask whoever runs its DNS to add one."],
    'DKIM' => ['s1._domainkey.example.org', "The sender's domain, example.org, publishes no DKIM key at s1._domainkey.example.org. Ask whoever runs its DNS to add the key the sending service gives."],
]);

it('reads a record by its tag as each RFC writes it', function (array $records, array $messages): void {
    $dns = passingDns();
    foreach ($records as $host => $texts) {
        $dns[(string) $host] = array_values(array_filter((array) $texts, is_string(...)));
    }

    useDns($dns);

    expect(ruleMessages(rulesCampaign(), SenderAuthentication::ID))->toBe($messages);
})->with([
    'SPF tag not first' => [['example.org' => ['some text v=spf1 inside']], ["The sender's domain, example.org, publishes no SPF record. Ask whoever runs its DNS to add one that includes the sending service."]],
    'SPF version run on' => [['example.org' => ['v=spf10 -all']], ["The sender's domain, example.org, publishes no SPF record. Ask whoever runs its DNS to add one that includes the sending service."]],
    'SPF alone, any case' => [['example.org' => ['V=SPF1']], []],
    'two SPF records' => [['example.org' => ['v=spf1 include:a.example.org ~all', 'v=spf1 include:b.example.org ~all']], ["The sender's domain, example.org, publishes 2 SPF records, and receivers treat more than one as none. Ask whoever runs its DNS to merge them into one."]],
    'DMARC in lower case' => [['_dmarc.example.org' => ['v=dmarc1; p=none']], ["The sender's domain, example.org, publishes no DMARC record at _dmarc.example.org. Ask whoever runs its DNS to add one."]],
    'DMARC with spaces' => [['_dmarc.example.org' => ['v = DMARC1; p=reject']], []],
    'two DMARC records' => [['_dmarc.example.org' => ['v=DMARC1; p=none', 'v=DMARC1; p=reject']], ["The sender's domain, example.org, publishes 2 DMARC records at _dmarc.example.org, and receivers treat more than one as none. Ask whoever runs its DNS to merge them into one."]],
    'DKIM key revoked' => [['s1._domainkey.example.org' => ['v=DKIM1; k=rsa; p=']], ["The sender's domain, example.org, publishes no DKIM key at s1._domainkey.example.org. Ask whoever runs its DNS to add the key the sending service gives."]],
    'DKIM key with spaces' => [['s1._domainkey.example.org' => ['v=DKIM1; k=rsa; p = MIGf']], []],
    'DKIM tag only inside another' => [['s1._domainkey.example.org' => ['v=DKIM1; n=see p=MIGf']], ["The sender's domain, example.org, publishes no DKIM key at s1._domainkey.example.org. Ask whoever runs its DNS to add the key the sending service gives."]],
]);

it('blocks a sender whose domain has no DKIM selector configured', function (): void {
    config(['aether-email-builder.sending.dkim_selectors' => []]);
    useDns(passingDns());

    expect(ruleMessages(rulesCampaign(), SenderAuthentication::ID))->toBe(['No DKIM selector is configured for example.org, so its DKIM key cannot be checked. Add the selector the sending service signs with to the `sending.dkim_selectors` config.']);
});

it('blocks when a lookup fails rather than passing an unchecked domain, still reporting the other records', function (): void {
    $records = passingDns();
    unset($records['example.org']);
    $resolver = useDns([...$records, '_dmarc.example.org' => new RuntimeException("The DNS lookup of '_dmarc.example.org' failed.")]);
    $campaign = rulesCampaign();

    expect(ruleMessages($campaign, SenderAuthentication::ID))->toBe([
        "The sender's domain, example.org, publishes no SPF record. Ask whoever runs its DNS to add one that includes the sending service.",
        "The sender's domain, example.org, could not be checked: The DNS lookup of '_dmarc.example.org' failed. Try again shortly.",
    ]);

    // A failed lookup is never kept, so the next check asks again
    $resolver->records = passingDns();
    Cache::forget('aether-email-builder:dns-txt:example.org');
    expect(ruleMessages($campaign, SenderAuthentication::ID))->toBe([]);
});

it('keeps an answer with no records for a minute, and one with records for ten', function (): void {
    $records = passingDns();
    unset($records['_dmarc.example.org']);
    $resolver = useDns($records);
    $campaign = rulesCampaign();
    expect(ruleMessages($campaign, SenderAuthentication::ID))->toHaveCount(1);

    $resolver->records = passingDns();
    $this->travel(59)->seconds();
    expect(ruleMessages($campaign, SenderAuthentication::ID))->toHaveCount(1);

    $this->travel(2)->seconds();
    expect(ruleMessages($campaign, SenderAuthentication::ID))->toBe([]);

    $resolver->records = [];
    $this->travel(538)->seconds();
    expect(ruleMessages($campaign, SenderAuthentication::ID))->toBe([]);

    // The SPF and DKIM answers were kept from the first check, the DMARC one from 61 seconds later
    $this->travel(2)->seconds();
    expect(ruleMessages($campaign, SenderAuthentication::ID))->toHaveCount(2);
});

it('joins the parts of a long TXT record and skips a record with no text', function (): void {
    expect(SystemDnsResolver::texts([
        ['host' => 'example.org', 'type' => 'TXT', 'txt' => 'v=spf1 ~all', 'entries' => ['v=spf1 ', '~all']],
        ['host' => 'example.org', 'type' => 'TXT', 'txt' => 'only txt'],
        ['host' => 'example.org', 'type' => 'TXT'],
    ]))->toBe(['v=spf1 ~all', 'only txt']);
});

it('looks each host up once across checks, and not at all for a campaign with no sender', function (): void {
    $resolver = useDns(passingDns());
    $campaign = rulesCampaign();

    ruleMessages($campaign, SenderAuthentication::ID);
    ruleMessages($campaign, SenderAuthentication::ID);
    expect($resolver->lookups)->toBe(['example.org', '_dmarc.example.org', 's1._domainkey.example.org']);

    expect(ruleMessages(rulesCampaign(['sender' => null]), SenderAuthentication::ID))->toBe([])
        ->and($resolver->lookups)->toHaveCount(3);
});

it('reads the sender from the editor’s unsaved value in live preview', function (): void {
    useDns([]);
    $campaign = rulesCampaign(['sender' => null]);
    $campaign->setSupplement('sender', 'news');

    expect(ruleMessages($campaign, SenderAuthentication::ID))->not->toBe([]);
});

it('blocks a campaign to a list whose complaint rate went over the limit until it is reviewed', function (mixed $rate, bool $reviewed, bool $blocks): void {
    useDns(passingDns());
    rulesList('aeb-list-rate', ['last_complaint_rate' => $rate, 'complaint_rate_reviewed' => $reviewed]);

    expect(ruleMessages(rulesCampaign(['lists' => ['aeb-list-rate']]), ComplaintRate::ID))->toBe($blocks
        ? ['The list Monthly news had a complaint rate of 0.31% on its last send, over 0.3%. Review its complaints in Sendy, then mark its rate reviewed in the list registry.']
        : []);
})->with([
    'over' => [0.31, false, true],
    'over, as text' => ['0.31', false, true],
    'at the limit' => [0.3, false, false],
    'over, reviewed' => [0.31, true, false],
    'not recorded' => [null, false, false],
]);

it('follows the configured complaint rate limit, and reads lists from the editor’s unsaved value', function (): void {
    useDns(passingDns());
    config(['aether-email-builder.sending.complaint_rate_limit' => 0.1]);
    rulesList('aeb-list-low', ['last_complaint_rate' => 0.2]);
    $campaign = rulesCampaign();
    $campaign->setSupplement('lists', ['aeb-list-low']);

    expect(ruleMessages($campaign, ComplaintRate::ID))->toHaveCount(1);
});

it('turns a list’s review off when a new rate is saved without it, and keeps it when both change', function (): void {
    $list = rulesList('aeb-list-saved', ['last_complaint_rate' => 0.5, 'complaint_rate_reviewed' => true]);
    $list->syncOriginal();

    $list->set('title', 'Renamed');
    EntrySaving::dispatch($list);
    expect($list->get('complaint_rate_reviewed'))->toBeTrue();

    $list->set('last_complaint_rate', 0.6);
    EntrySaving::dispatch($list);
    expect($list->get('complaint_rate_reviewed'))->toBeFalse();

    $list->syncOriginal();
    $list->set('last_complaint_rate', 0.7);
    $list->set('complaint_rate_reviewed', true);
    EntrySaving::dispatch($list);
    expect($list->get('complaint_rate_reviewed'))->toBeTrue();
});

it('reads a rate saved in another form as the same rate', function (mixed $stored, float $saved): void {
    $list = rulesList('aeb-list-whole', ['last_complaint_rate' => $stored, 'complaint_rate_reviewed' => true]);
    $list->syncOriginal();
    $list->set('last_complaint_rate', $saved);
    $list->set('title', 'Renamed');
    EntrySaving::dispatch($list);

    expect($list->get('complaint_rate_reviewed'))->toBeTrue();
})->with([
    'a whole number as a float' => [1, 1.0],
    'text as a number' => ['0.5', 0.5],
]);

it('leaves a campaign’s fields alone when a campaign is saved', function (): void {
    $campaign = rulesCampaign(['last_complaint_rate' => 1, 'complaint_rate_reviewed' => true]);
    $campaign->syncOriginal();
    $campaign->set('last_complaint_rate', 2);
    EntrySaving::dispatch($campaign);

    expect($campaign->get('complaint_rate_reviewed'))->toBeTrue();
});

it('refuses DKIM selectors and a complaint rate limit not shaped as the config file describes', function (Closure $read): void {
    expect($read)->toThrow(InvalidArgumentException::class);
})->with([
    'selectors not a map' => [fn (): array => GenericRules::dkimSelectors('s1')],
    'no selectors for a domain' => [fn (): array => GenericRules::dkimSelectors(['example.org' => []])],
    'a selector that is not a name' => [fn (): array => GenericRules::dkimSelectors(['example.org' => ['s1; drop']])],
    'limit as text' => [fn (): float => GenericRules::complaintRateLimit('0.3')],
    'limit over 100' => [fn (): float => GenericRules::complaintRateLimit(101)],
    'limit below 0' => [fn (): float => GenericRules::complaintRateLimit(-1)],
]);

it('reads DKIM selectors by lower-case domain', function (): void {
    expect(GenericRules::dkimSelectors(['Example.ORG' => ['s1', 's2']]))->toBe(['example.org' => ['s1', 's2']])
        ->and(GenericRules::dkimSelectors(null))->toBe([])
        ->and(GenericRules::complaintRateLimit(0.3))->toBe(0.3);
});

it('lets a host rule read the lists a campaign goes to, with the fields the host adds to them', function (): void {
    useDns(passingDns());
    rulesList('aeb-list-patients', ['provenance' => 'patient_derived']);
    rulesList('aeb-list-press', ['provenance' => 'public']);
    app(PreflightRules::class)->add(new class implements PreflightRule
    {
        public function check(PreflightCampaign $campaign): array
        {
            $findings = [];
            foreach ($campaign->lists() as $list) {
                if ($list->value('provenance') === 'patient_derived' && $list->value('authorization_basis') === null) {
                    $findings[] = Finding::blocker('example.authorization_basis', "Record the authorization basis of {$list->id}.", '45 CFR 164.508');
                }
            }

            return $findings;
        }
    });

    $campaign = rulesCampaign(['lists' => ['aeb-list-press', 'aeb-list-patients', 'aeb-missing']]);
    expect(ruleMessages($campaign, 'example.authorization_basis'))->toBe(['Record the authorization basis of aeb-list-patients.']);

    $campaign->setSupplement('lists', ['aeb-list-press']);
    expect(ruleMessages($campaign, 'example.authorization_basis'))->toBe([]);
});

it('gives a list with no registry entry no fields', function (): void {
    $list = new CampaignList('aeb-list-bare', 'Bare', 'sendy-bare', 'default', null);

    expect($list->value('provenance'))->toBeNull()
        ->and(app(CampaignLists::class)->find('aeb-missing'))->toBeNull();
});
