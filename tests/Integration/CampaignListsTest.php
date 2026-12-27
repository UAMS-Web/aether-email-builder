<?php

declare(strict_types=1);

use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\TemplateBlueprints;

/**
 * The list registry records each sending service list by its identifier and metadata, never its members,
 * and a campaign picks its lists, its approved sender, its send time and its tracking.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignListsTest.php
 */

/**
 * A list registry entry, built in memory, that `Entry::find()` returns by its identifier.
 *
 * @param  array<string, mixed>  $data  The entry's data.
 */
function registryEntry(string $id, array $data, bool $published = true, ?string $collection = null): EntryObject
{
    $handle = $collection ?? ServiceProvider::listCollection();
    $lists = Collection::make($handle);
    Blink::put('collection-'.$handle, $lists);

    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id($id);
    $entry->collection($lists);
    $entry->published($published);
    $entry->data($data);
    Entry::partialMock()->shouldReceive('find')->with($id)->andReturn($entry);

    return $entry;
}

/**
 * The list collection's one blueprint.
 */
function listBlueprint(): Blueprint
{
    $blueprint = Collection::make(ServiceProvider::listCollection())->entryBlueprint();
    if (! $blueprint instanceof Blueprint) {
        throw new RuntimeException('The list collection has no blueprint.');
    }

    return $blueprint;
}

/**
 * A blueprint's field types, by field handle.
 *
 * @return array<string, string>
 */
function listFieldTypes(Blueprint $blueprint): array
{
    $types = [];
    foreach ($blueprint->fields()->all() as $handle => $field) {
        $type = $field instanceof Field ? $field->type() : null;
        if (is_string($type)) {
            $types[(string) $handle] = $type;
        }
    }

    return $types;
}

/**
 * The validation rules of one of a blueprint's fields.
 *
 * @return list<mixed>
 */
function listFieldRules(Blueprint $blueprint, string $handle): array
{
    $field = $blueprint->field($handle);
    $all = $field instanceof Field ? $field->rules() : [];
    $rules = is_array($all) ? $all[$handle] ?? [] : [];

    return is_array($rules) ? array_values($rules) : [];
}

/**
 * The fields of the Sending tab of a template's campaign blueprint, by handle.
 *
 * @return array<string, array<string, mixed>>
 */
function sendingFields(): array
{
    $contents = TemplateBlueprints::contents(new EmailTemplate('newsletter', 'Newsletter', 'aether-email-builder::email.layouts.newsletter', ['email_text'], 'newsletter'), 1);
    $listed = data_get($contents, 'tabs.sending.sections.0.fields');
    $fields = [];
    foreach (is_array($listed) ? $listed : [] as $field) {
        if (is_array($field) && is_string($field['handle'] ?? null) && is_array($field['field'] ?? null)) {
            /** @var array<string, mixed> $config */
            $config = $field['field'];
            $fields[$field['handle']] = $config;
        }
    }

    return $fields;
}

it("serves the list blueprint as the list collection's, with a name, a Sendy list ID, a complaint rate and its review beside Statamic's slug", function (): void {
    $blueprint = listBlueprint();

    expect($blueprint->handle())->toBe('campaign_list')
        ->and(listFieldTypes($blueprint))->toBe(['title' => 'text', 'sendy_list_id' => 'text', 'last_complaint_rate' => 'float', 'complaint_rate_reviewed' => 'toggle', 'slug' => 'slug'])
        ->and(listFieldRules($blueprint, 'sendy_list_id'))->toContain('required');
});

it('follows the configured list collection', function (): void {
    config(['aether-email-builder.list_collection' => 'mailing_lists']);
    expect(ServiceProvider::listCollection())->toBe('mailing_lists');

    config(['aether-email-builder.list_collection' => '']);
    expect(ServiceProvider::listCollection())->toBe('campaign_lists');
});

it('reads a published registry entry as its list, with the site that owns it', function (): void {
    $entry = registryEntry('aeb-list-news', ['title' => 'Monthly news', 'sendy_list_id' => ' abc123 ', 'last_complaint_rate' => '0.12']);

    expect(app(CampaignLists::class)->find('aeb-list-news'))->toEqual(new CampaignList('aeb-list-news', 'Monthly news', 'abc123', 'default', 0.12, false, $entry));
});

it('reads an unrecorded or malformed complaint rate as not recorded', function (mixed $rate): void {
    registryEntry('aeb-list-rate', ['title' => 'News', 'sendy_list_id' => 'abc', 'last_complaint_rate' => $rate]);

    expect(app(CampaignLists::class)->find('aeb-list-rate')?->lastComplaintRate)->toBeNull();
})->with([null, 'high', '']);

it('finds no list for an unpublished entry, an entry of another collection, or no entry', function (): void {
    registryEntry('aeb-list-draft', ['title' => 'Draft', 'sendy_list_id' => 'abc'], published: false);
    registryEntry('aeb-page', ['title' => 'A page'], collection: 'pages');
    Entry::partialMock()->shouldReceive('find')->with('aeb-missing')->andReturn(null);

    expect(app(CampaignLists::class)->find('aeb-list-draft'))->toBeNull()
        ->and(app(CampaignLists::class)->find('aeb-page'))->toBeNull()
        ->and(app(CampaignLists::class)->find('aeb-missing'))->toBeNull();
});

it('reads the registry entries a campaign names, once each, in its order', function (mixed $value, array $ids): void {
    $campaign = registryEntry('aeb-campaign', [CampaignLists::CAMPAIGN_FIELD => $value], collection: 'campaigns');

    expect(CampaignLists::namedBy($campaign))->toBe($ids);
})->with([
    'several' => [['b', 'a', 'b', '', 5], ['b', 'a']],
    'one' => ['a', ['a']],
    'none' => [null, []],
]);

it('reads the approved senders from the config, a reply-to defaulting to the from address', function (): void {
    $senders = Senders::fromConfig([
        'news' => ['name' => 'UAMS News', 'email' => 'news@example.org'],
        'alumni' => ['name' => 'Alumni', 'email' => 'alumni@example.org', 'reply_to' => 'help@example.org'],
    ]);

    expect($senders->find('news'))->toEqual(new Sender('UAMS News', 'news@example.org', 'news@example.org'))
        ->and($senders->find('alumni')?->replyTo)->toBe('help@example.org')
        ->and($senders->find('other'))->toBeNull()
        ->and($senders->options())->toBe(['news' => 'UAMS News <news@example.org>', 'alumni' => 'Alumni <alumni@example.org>'])
        ->and(Senders::fromConfig(null)->options())->toBe([]);
});

it('refuses senders not shaped as the config file describes', function (mixed $config): void {
    expect(fn (): Senders => Senders::fromConfig($config))->toThrow(InvalidArgumentException::class);
})->with([
    'not a list' => ['news@example.org'],
    'no handle' => [[['name' => 'News', 'email' => 'news@example.org']]],
    'no name' => [['news' => ['email' => 'news@example.org']]],
    'bad address' => [['news' => ['name' => 'News', 'email' => 'news']]],
]);

it('offers a campaign lists or pasted addresses, its lists from the registry, the approved senders, a send time and aggregate-only tracking by default', function (): void {
    config(['aether-email-builder.sending.senders' => ['news' => ['name' => 'UAMS News', 'email' => 'news@example.org']]]);
    $fields = sendingFields();

    expect(array_keys($fields))->toBe(['audience', 'lists', 'sender', 'reply_to_author', 'send_at', 'tracking', 'tracking_justification'])
        ->and($fields['audience'])->toMatchArray(['type' => 'button_group', 'options' => ['lists' => 'Lists', 'addresses' => 'Pasted addresses'], 'default' => 'lists'])
        ->and($fields['lists'])->toMatchArray(['type' => 'entries', 'collections' => ['campaign_lists'], 'create' => false, 'if' => ['audience' => 'equals lists']])
        ->and($fields['sender'])->toMatchArray(['type' => 'select', 'options' => ['news' => 'UAMS News <news@example.org>']])
        ->and($fields['reply_to_author'])->toMatchArray(['type' => 'toggle'])
        ->and($fields['send_at'])->toMatchArray(['type' => 'date', 'time_enabled' => true])
        ->and($fields['tracking'])->toMatchArray(['type' => 'button_group', 'default' => 'aggregate'])
        ->and(array_keys(is_array($fields['tracking']['options'] ?? null) ? $fields['tracking']['options'] : []))->toBe(['aggregate', 'per_recipient'])
        ->and($fields['tracking_justification']['validate'])->toBe(['required_if:tracking,per_recipient']);
});

it('says that a campaign goes out when Send campaign is run, or at its time, with no limit to five-minute marks', function (): void {
    expect(sendingFields()['send_at']['instructions'] ?? null)->toBeString()
        ->toContain('Send campaign', 'Leave this blank', 'held until that time')
        ->not->toContain('five-minute')
        ->not->toContain('as soon as it is approved');
});

it('keeps every address field out of the registry and the campaign, so no subscriber address is stored', function (): void {
    $contents = TemplateBlueprints::contents(new EmailTemplate('newsletter', 'Newsletter', 'aether-email-builder::email.layouts.newsletter', ['email_text'], 'newsletter'), 1);
    $types = [];
    array_walk_recursive($contents, static function (mixed $value, mixed $key) use (&$types): void {
        if ($key === 'type' && is_string($value)) {
            $types[] = $value;
        }
    });

    expect(listFieldTypes(listBlueprint()))->not->toContain('email')
        ->and(array_keys(listFieldTypes(listBlueprint())))->not->toContain('email')
        ->and(array_keys(listFieldTypes(listBlueprint())))->not->toContain('subscribers')
        ->and(array_keys(listFieldTypes(listBlueprint())))->not->toContain('members')
        ->and($types)->not->toContain('email');
});
