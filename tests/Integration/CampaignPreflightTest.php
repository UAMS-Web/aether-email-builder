<?php

declare(strict_types=1);

use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignSource;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightResult;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;
use UAMSWeb\Aether\EmailBuilder\Preflight\RulePack;
use UAMSWeb\Aether\EmailBuilder\Preflight\Rules\GenericRules;
use UAMSWeb\Aether\EmailBuilder\Preflight\Rules\Unsubscribe;
use UAMSWeb\Aether\EmailBuilder\Preflight\Severity;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;

/**
 * A campaign is checked against the generic rules and any the host adds, and every finding names its rule and cites its authority.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignPreflightTest.php
 */

/**
 * Brand values with a postal address.
 */
function preflightBrand(): BrandValues
{
    return new BrandValues(siteName: 'Example Health', postalAddress: ['100 Main Street', 'Springfield, AR 72000'], postalAddressSource: 'the brand config');
}

/**
 * The newsletter template.
 */
function preflightTemplate(): EmailTemplate
{
    $template = app(EmailTemplateRegistry::class)->find('newsletter');
    if (! $template instanceof EmailTemplate) {
        throw new RuntimeException('The newsletter template is not registered.');
    }

    return $template;
}

/**
 * Blocks that pass every generic rule: a heading, enough text for one image, and the image.
 *
 * @return list<array<string, mixed>>
 */
function preflightBlocks(): array
{
    return [
        ['type' => 'email_heading', 'text' => 'Clinic hours', 'level' => 'h2'],
        ['type' => 'email_text', 'text' => str_repeat('The clinic is open on weekdays. ', 10)],
        ['type' => 'email_image', 'url' => 'https://example.com/clinic.png', 'alt' => 'The clinic entrance'],
    ];
}

/**
 * Check a campaign built from its parts.
 *
 * @param  list<array<string, mixed>>|null  $blocks  The blocks, or null for {@see preflightBlocks()}.
 * @param  BrandValues|null  $brand  The brand values, or null for {@see preflightBrand()}.
 */
function preflightCheck(?array $blocks = null, ?BrandValues $brand = null, string $subject = 'Spring news', string $preheader = 'Clinic hours and more'): PreflightResult
{
    return app(CampaignPreflight::class)->checkSource(new CampaignSource(preflightTemplate(), $blocks ?? preflightBlocks(), $brand ?? preflightBrand(), $subject, $preheader));
}

/**
 * The rule, severity and message of each finding, for comparing whole results.
 *
 * @return list<string>
 */
function preflightFindings(PreflightResult $result): array
{
    return array_map(fn (Finding $finding): string => "{$finding->rule} {$finding->severity->value}: {$finding->message}", $result->findings);
}

/**
 * A campaign entry on the newsletter blueprint, built in memory and never saved.
 *
 * @param  array<string, mixed>  $data  The entry's data.
 */
function preflightEntry(array $data): EntryObject
{
    $collection = Collection::make('campaigns');
    Blink::put('collection-campaigns', $collection);

    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->collection($collection);
    $entry->blueprint('newsletter');
    $entry->data($data);

    return $entry;
}

it('passes a campaign that meets every generic rule', function (): void {
    $result = preflightCheck();

    expect(preflightFindings($result))->toBe([])
        ->and($result->passes())->toBeTrue();
});

it('blocks a campaign on a site with no postal address, naming where to add one', function (): void {
    $result = app(CampaignPreflight::class)->check(preflightEntry(['subject' => 'Spring news', 'preheader' => 'Hours', 'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]]]));

    expect($result->passes())->toBeFalse()
        ->and(array_map(fn (Finding $finding): array => $finding->toArray(), $result->blockers()))->toBe([[
            'rule' => 'generic.postal_address',
            'severity' => 'blocker',
            'message' => "The sending site has no postal address for the footer. Add one to the `aether-email-builder.brand` config for the site 'default'.",
            'authority' => 'CAN-SPAM Act, 15 U.S.C. 7704(a)(5)(A)(iii): a commercial email carries a valid physical postal address of the sender',
        ]]);
});

it('names the brand values when a host resolver gives no address source', function (): void {
    $result = preflightCheck(brand: new BrandValues(siteName: 'Clinic'));

    expect(preflightFindings($result))->toBe(["generic.postal_address blocker: The sending site has no postal address for the footer. Add one to the brand values of the site 'Clinic'."]);
});

it('blocks each image with no alternative text, and an image in rich text, even when the campaign does not compile', function (): void {
    $blocks = [
        ...preflightBlocks(),
        ['type' => 'email_image', 'url' => 'https://example.com/a.png', 'alt' => ' '],
        ['type' => 'email_image', 'url' => 'https://example.com/b.png'],
        ['type' => 'text', 'text' => '<p>Hi <IMG src="https://example.com/c.gif"></p>'],
        ...array_fill(0, 3, ['type' => 'email_text', 'text' => str_repeat('More words here. ', 20)]),
    ];

    expect(preflightFindings(preflightCheck($blocks)))->toBe([
        'campaign.compiles blocker: Block 3, an image, has no alternative text.',
        'generic.alt_text blocker: Block 3, an image, has no alternative text. Describe what the image shows, or mark it decorative if it adds nothing a reader needs.',
        'generic.alt_text blocker: Block 4, an image, has no alternative text. Describe what the image shows, or mark it decorative if it adds nothing a reader needs.',
        "generic.alt_text blocker: Block 5's rich text holds an image. Remove it and add the image as an image block with alternative text.",
    ]);
});

it('runs the rules on a campaign that does not compile, without the compiled parts', function (): void {
    $seen = [];
    app(PreflightRules::class)->add(new class($seen) implements PreflightRule
    {
        /**
         * @param  list<bool>  $seen  Whether each campaign checked had compiled parts.
         */
        public function __construct(private array &$seen) {}

        public function check(PreflightCampaign $campaign): array
        {
            $this->seen[] = $campaign->compiled instanceof CompiledCampaign;

            return [];
        }
    });

    preflightCheck();
    $result = preflightCheck([['type' => 'email_button', 'label' => 'Go', 'url' => 'javascript:alert(1)']]);

    expect($seen)->toBe([true, false])
        ->and($result->blockers()[0]->rule)->toBe('campaign.compiles');
});

it('blocks a campaign that cannot be read', function (): void {
    $collection = Collection::make('pages');
    Blink::put('collection-pages', $collection);
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->collection($collection);
    $entry->data(['title' => 'About']);

    $result = app(CampaignPreflight::class)->check($entry);

    expect(preflightFindings($result))->toBe(["campaign.readable blocker: The unsaved campaign uses the blueprint 'page', which is not a registered email template."]);
});

it('checks the subject line', function (string $subject, array $expected): void {
    expect(preflightFindings(preflightCheck(subject: $subject)))->toBe($expected);
})->with([
    'blank' => [' ', ['generic.subject blocker: The campaign has no subject. Add a subject.']],
    'a reply prefix' => ['Re: your visit', ["generic.subject blocker: The subject starts with 'Re:', which suggests a reply or forward. Remove it."]],
    'a short forward prefix' => ['Fw: news', ["generic.subject blocker: The subject starts with 'Fw:', which suggests a reply or forward. Remove it."]],
    'a forward prefix' => ['FWD : news', ["generic.subject blocker: The subject starts with 'FWD :', which suggests a reply or forward. Remove it."]],
    'a word starting with re' => ['Research news', []],
    'sixty characters' => [str_repeat('a', 60), []],
    'sixty-one characters' => [str_repeat('a', 61), ['generic.subject warning: The subject is 61 characters, over 60, so mail clients will cut it off. Shorten it.']],
    'all capitals' => ['FLU SHOTS NOW', ['generic.subject warning: The subject is all capitals, which reads as shouting and is often filtered as spam. Use sentence case.']],
    'one word in capitals' => ['UAMS', []],
    'two words in capitals' => ['UAMS NEWS', ['generic.subject warning: The subject is all capitals, which reads as shouting and is often filtered as spam. Use sentence case.']],
    'an acronym and a capitalized word' => ['UAMS: A', []],
    'capitals and digits with one lowercase letter' => ['FLU SHOTS 2027 x', []],
]);

it('checks the preheader', function (string $preheader, array $expected): void {
    expect(preflightFindings(preflightCheck(preheader: $preheader)))->toBe($expected);
})->with([
    'spaces' => ['   ', ['generic.preheader warning: The campaign has no preheader, so mail clients show the first text they find after the subject. Add a preheader.']],
    'blank' => ['', ['generic.preheader warning: The campaign has no preheader, so mail clients show the first text they find after the subject. Add a preheader.']],
    'one hundred characters' => [str_repeat('é', 100), []],
    'one hundred and one characters' => [str_repeat('é', 101), ['generic.preheader warning: The preheader is 101 characters, over 100, so mail clients will cut it off. Shorten it.']],
]);

it('warns when a heading skips a level going down', function (): void {
    $heading = fn (string $level): array => ['type' => 'email_heading', 'text' => 'Heading', 'level' => $level];
    $blocks = [$heading('h1'), $heading('h3'), $heading('h2'), $heading('h1'), $heading('h2'), $heading('h3'), ...array_slice(preflightBlocks(), 1)];

    expect(preflightFindings(preflightCheck($blocks)))->toBe([
        'generic.heading_order warning: Block 1, a level 3 heading, follows a level 1 heading. Use level 2 so a screen reader user does not miss a level.',
    ]);
});

it('reads a heading level as the compiler renders it, level 2 when it is missing or unknown', function (): void {
    $blocks = [
        ['type' => 'email_heading', 'text' => 'One', 'level' => 'h1'],
        ['type' => 'email_heading', 'text' => 'No level'],
        ['type' => 'email_heading', 'text' => 'Three', 'level' => 'h3'],
        ['type' => 'email_heading', 'text' => 'One', 'level' => 'h1'],
        ['type' => 'email_heading', 'text' => 'Five', 'level' => 'h5'],
        ...array_slice(preflightBlocks(), 1),
    ];

    expect(preflightFindings(preflightCheck($blocks)))->toBe([]);
});

it('warns when the images have too few words of text beside them', function (int $words, array $expected): void {
    $image = ['type' => 'email_image', 'url' => 'https://example.com/a.png', 'alt' => 'A long description of the photograph that is not counted'];
    $blocks = [['type' => 'email_text', 'text' => trim(str_repeat('word ', $words))], $image, $image];

    expect(preflightFindings(preflightCheck($blocks)))->toBe($expected);
})->with([
    'ninety-nine words for two images' => [99, ['generic.image_text_ratio warning: The campaign has 2 images and 99 words of text, under the 100 words its images call for. Add text, or use fewer images.']],
    'a hundred words for two images' => [100, []],
]);

it('counts the words a reader sees, not the addresses of links and buttons', function (): void {
    $blocks = [
        ['type' => 'email_text', 'text' => 'Join us.'],
        ['type' => 'email_button', 'label' => 'Buy tickets', 'url' => 'https://example.com/gala?utm_source=email&utm_medium=newsletter&utm_campaign=spring_gala_2027'],
        ['type' => 'text', 'text' => '<p>Read <a href="mailto:gala@example.com?subject=Spring%20gala%20tickets">the details</a></p>'],
        ['type' => 'email_image', 'url' => 'https://example.com/a.png', 'alt' => 'A'],
    ];

    expect(preflightFindings(preflightCheck($blocks)))->toBe(['generic.image_text_ratio warning: The campaign has 1 image and 7 words of text, under the 50 words its images call for. Add text, or use fewer images.']);
});

it('warns when the compiled HTML is near the size at which Gmail cuts a message off', function (): void {
    // Measure the email around the text, so each case lands where it means to
    $blocks = fn (int $letters): array => [['type' => 'email_text', 'text' => str_repeat('a', $letters)]];
    $empty = app(CampaignCompiler::class)->compileBlocks(preflightTemplate(), $blocks(1), preflightBrand(), 'Spring news', 'Clinic hours and more')->html->bytes - 1;
    $near = (int) floor(CompiledEmail::CLIP_BYTES * CompiledEmail::NEAR_CLIP_SHARE);
    $warning = fn (int $size): string => "generic.message_size warning: The email's HTML is {$size} KB. Gmail cuts a message off at about 102 KB and hides the rest, which ends with the unsubscribe link. Remove blocks, or split the campaign in two.";

    expect(preflightFindings(preflightCheck($blocks($near - $empty - 1))))->toBe([])
        ->and(preflightFindings(preflightCheck($blocks($near - $empty))))->toBe([$warning(91)])
        ->and(preflightFindings(preflightCheck($blocks(150 * 1024 - $empty))))->toBe([$warning(150)]);
});

it('counts each character of Japanese or Chinese text as a word', function (): void {
    $blocks = [['type' => 'email_text', 'text' => str_repeat('診療時間のお知らせ。', 5)], ['type' => 'email_image', 'url' => 'https://example.com/a.png', 'alt' => 'A']];

    expect(preflightFindings(preflightCheck($blocks)))->toBe([]);
});

it('reads the limits from the preflight config', function (): void {
    config(['aether-email-builder.preflight' => ['subject_max_length' => 5, 'preheader_max_length' => 3, 'words_per_image' => 1000]]);
    app()->forgetInstance(PreflightRules::class);

    expect(preflightFindings(preflightCheck(subject: 'Spring', preheader: 'Hours')))->toBe([
        'generic.subject warning: The subject is 6 characters, over 5, so mail clients will cut it off. Shorten it.',
        'generic.preheader warning: The preheader is 5 characters, over 3, so mail clients will cut it off. Shorten it.',
        'generic.image_text_ratio warning: The campaign has 1 image and 62 words of text, under the 1000 words its images call for. Add text, or use fewer images.',
    ]);
});

it('refuses a preflight config not shaped as documented', function (mixed $config, string $message): void {
    expect(fn (): GenericRules => GenericRules::fromConfig($config))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not an array' => ['60', 'is not an array'],
    'an unknown key' => [['subject_length' => 60], "has the unknown key 'subject_length'"],
    'zero' => [['words_per_image' => 0], '`aether-email-builder.preflight.words_per_image` config is not a positive whole number'],
    'a string' => [['subject_max_length' => '60'], 'is not a positive whole number'],
]);

it('blocks compiled parts with no unsubscribe link', function (string $html, string $text, array $expected): void {
    $source = new CampaignSource(preflightTemplate(), preflightBlocks(), preflightBrand(), 'News');
    $compiled = new CompiledCampaign('News', '', new CompiledEmail($html), $text);

    expect(array_map(fn (Finding $finding): string => $finding->message, (new Unsubscribe)->check(new PreflightCampaign($source, $compiled, null, '[u&s]'))))->toBe($expected);
})->with([
    'both parts carry it' => ['<a href="[u&amp;s]">Unsubscribe</a>', 'Unsubscribe: [u&s]', []],
    'the HTML part links to it unescaped' => ['<a href="[u&s]">Unsubscribe</a>', 'Unsubscribe: [u&s]', ['The compiled HTML part has no unsubscribe link to [u&s].']],
    'the text part lacks it' => ['<a href="[u&amp;s]">Unsubscribe</a>', 'Unsubscribe', ['The compiled text part has no unsubscribe link to [u&s].']],
    'neither part carries it' => ['<p></p>', '', ['The compiled HTML and text parts have no unsubscribe link to [u&s].']],
]);

it('checks the unsubscribe placeholder the compiler is configured with', function (): void {
    config(['aether-email-builder.unsubscribe_placeholder' => '{unsubscribe_url}']);

    expect(preflightFindings(preflightCheck()))->toBe([]);
});

it('blocks an entry whose blueprint was removed', function (): void {
    $entry = preflightEntry(['subject' => 'News']);
    $entry->blueprint('retired_template');

    expect(preflightFindings(app(CampaignPreflight::class)->check($entry)))->toBe(['campaign.readable blocker: The unsaved campaign uses a blueprint that no longer exists, so it has no registered email template.']);
});

it('blocks a postal address of blank lines', function (): void {
    expect(preflightFindings(preflightCheck(brand: new BrandValues(siteName: 'Clinic', postalAddress: ['', ' '], postalAddressSource: ' '))))
        ->toBe(["generic.postal_address blocker: The sending site has no postal address for the footer. Add one to the brand values of the site 'Clinic'."]);
});

it('adds a host pack after the generic rules, and every finding cites its authority', function (): void {
    $rule = new class implements PreflightRule
    {
        public function check(PreflightCampaign $campaign): array
        {
            return $campaign->profile() === 'newsletter' ? [Finding::warning('host.example', 'A host warning.', 'Host policy')] : [];
        }
    };
    app(PreflightRules::class)->add(new class($rule) implements RulePack
    {
        public function __construct(private PreflightRule $rule) {}

        public function rules(): array
        {
            return [$this->rule];
        }
    });

    $result = preflightCheck(subject: 'RE: hello');

    expect(array_map(fn (Finding $finding): string => $finding->rule, $result->findings))->toBe(['generic.subject', 'host.example'])
        ->and($result->toArray())->toBe([
            'passes' => false,
            'blockers' => [['rule' => 'generic.subject', 'severity' => 'blocker', 'message' => "The subject starts with 'RE:', which suggests a reply or forward. Remove it.", 'authority' => 'CAN-SPAM Act, 15 U.S.C. 7704(a)(2): a subject heading must not mislead the recipient about the message']],
            'warnings' => [['rule' => 'host.example', 'severity' => 'warning', 'message' => 'A host warning.', 'authority' => 'Host policy']],
        ]);
});

it('refuses a finding with no rule, message or authority', function (string $rule, string $message, string $authority, string $missing): void {
    expect(fn (): Finding => new Finding($rule, Severity::Warning, $message, $authority))->toThrow(InvalidArgumentException::class, "A preflight finding needs a {$missing}.");
})->with([
    'rule' => [' ', 'm', 'a', 'rule'],
    'message' => ['r', '', 'a', 'message'],
    'authority' => ['r', 'm', "\n", 'authority'],
]);
