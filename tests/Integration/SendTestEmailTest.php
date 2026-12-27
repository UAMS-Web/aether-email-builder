<?php

declare(strict_types=1);

use Illuminate\Mail\PendingMail;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Statamic\Auth\File\User as UserObject;
use Statamic\Auth\PermissionCache;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Permission;
use Statamic\Facades\User;
use Statamic\Fields\Fields;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use UAMSWeb\Aether\EmailBuilder\Actions\SendTestEmail;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Mail\TestCampaignMail;

/**
 * The test-send action mails a campaign, as saved, to a few typed addresses, marked as a test, and writes nothing.
 *
 * @command  vendor/bin/pest tests/Integration/SendTestEmailTest.php
 */

/**
 * A campaign entry built in memory and never saved, which the entry repository finds by its id.
 *
 * @param  string  $collection  The collection's handle.
 * @param  string  $preheader  The campaign's preheader.
 */
function testSendEntry(string $collection = 'campaigns', string $preheader = 'Clinic hours'): EntryObject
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

    $entry->data(['title' => 'Spring', 'subject' => 'Spring news', 'preheader' => $preheader, 'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Saved paragraph']]]]]);
    Entry::partialMock()->shouldReceive('find')->with($entry->id())->andReturn($entry);

    return $entry;
}

/**
 * A user built in memory and never saved, holding only the given permissions unless a super user.
 *
 * @param  string  $id  The user's id.
 * @param  list<string>  $permissions  The permissions, as a role would grant them.
 * @param  bool  $super  Whether the user is a super user, who holds every permission.
 */
function testSendUser(string $id, array $permissions = [], bool $super = false): UserObject
{
    $user = User::make();
    if (! $user instanceof UserObject) {
        throw new RuntimeException('Statamic made no user.');
    }

    $user->id($id);
    $user->email("{$id}@example.test");
    if ($super) {
        $user->makeSuper();
    } else {
        app(PermissionCache::class)->put($id, collect($permissions));
    }

    return $user;
}

/**
 * The test-send action's form fields.
 *
 * @param  SendTestEmail  $action  The action.
 */
function testSendFields(SendTestEmail $action): Fields
{
    $fields = $action->fields();
    if (! $fields instanceof Fields) {
        throw new RuntimeException('The action has no fields.');
    }

    return $fields;
}

/**
 * Where a piece of text first appears in another, failing when it does not.
 *
 * @param  string  $haystack  The text searched.
 * @param  string  $needle  The text looked for.
 */
function testSendPosition(string $haystack, string $needle): int
{
    $at = strpos($haystack, $needle);
    if ($at === false) {
        throw new RuntimeException("'{$needle}' is not in the text.");
    }

    return $at;
}

/**
 * What a test send must leave alone: the campaign's data and whether it is published.
 *
 * @param  EntryObject  $entry  The campaign entry.
 * @return array{0: mixed, 1: mixed}
 */
function testSendState(EntryObject $entry): array
{
    $data = $entry->data();

    return [$data instanceof Illuminate\Support\Collection ? $data->all() : $data, $entry->published()];
}

/**
 * Run the action through the Control Panel's entry action endpoint.
 *
 * @param  EntryObject  $entry  The campaign entry.
 * @param  string  $recipients  The form's addresses.
 * @return TestResponse<Response>
 */
function testSendPost(EntryObject $entry, string $recipients): TestResponse
{
    // Let the route find the unsaved collection, passing every other call to the real repository
    $collection = $entry->collection();
    $repository = Collection::getFacadeRoot();
    if (! $repository instanceof MockInterface) {
        $repository = Mockery::mock($repository);
        Collection::swap($repository);
    }

    $repository->shouldReceive('findByHandle')->with('campaigns')->andReturn($collection);

    $url = cp_route('collections.entries.actions.run', ['collection' => 'campaigns']);
    if (! is_string($url)) {
        throw new RuntimeException('There is no entry action route.');
    }

    return test()->postJson($url, [
        'action' => SendTestEmail::handle(),
        'selections' => [$entry->id()],
        'values' => ['recipients' => $recipients],
        'context' => [],
    ]);
}

beforeEach(function (): void {
    config(['aether-email-builder.brand.default.postal_address' => "100 Main Street\nSpringfield, AR 72000"]);
    RateLimiter::clear('aether-email-builder:test-send:aeb-sender');
    RateLimiter::clear('aether-email-builder:test-send:aeb-super');
});

it("mails a multipart test with a marked subject, a banner and the campaign's own plain-text part", function (): void {
    config(['mail.default' => 'array']);
    $entry = testSendEntry();
    test()->actingAs(testSendUser('aeb-super', super: true));

    $message = (new SendTestEmail)->run(collect([$entry]), ['recipients' => 'one@example.test, two@example.test']);

    $compiled = app(CampaignCompiler::class)->compile($entry);
    $transport = Mail::mailer('array')->getSymfonyTransport();
    if (! $transport instanceof ArrayTransport) {
        throw new RuntimeException('The array mailer is not configured.');
    }

    $sent = $transport->messages();
    expect($message)->toBe('Test email sent to 2 addresses.')
        ->and($sent)->toHaveCount(2);

    $first = $sent->first();
    $email = $first instanceof SentMessage ? $first->getOriginalMessage() : null;
    if (! $email instanceof Email) {
        throw new RuntimeException('No email was sent.');
    }

    $second = $sent->last();
    $other = $second instanceof SentMessage ? $second->getOriginalMessage() : null;
    expect($other instanceof Email ? array_map(fn (Address $address): string => $address->getAddress(), $other->getTo()) : null)->toBe(['two@example.test']);

    $text = str_replace('[unsubscribe]', TestCampaignMail::SAMPLE_UNSUBSCRIBE, $compiled->text);
    $html = (string) $email->getHtmlBody();
    expect($email->getSubject())->toBe('[Test] Spring news')
        ->and(array_map(fn (Address $address): string => $address->getAddress(), $email->getTo()))->toBe(['one@example.test'])
        ->and($email->getTextBody())->toBe($text)
        ->and($text)->not->toContain('[unsubscribe]')->toContain('Saved paragraph')
        ->and($html)->toContain('<strong>Test send.</strong>')
        ->toContain('href="'.TestCampaignMail::SAMPLE_UNSUBSCRIBE.'"')
        ->not->toContain('[unsubscribe]')
        ->and(testSendPosition($html, 'Test send.'))->toBeGreaterThan(testSendPosition($html, 'class="aeb-preheader"'))
        ->and(testSendPosition($html, 'Test send.'))->toBeLessThan(testSendPosition($html, 'Saved paragraph'))
        ->and(substr_count($html, TestCampaignMail::BANNER))->toBe(1)
        ->and(str_replace("\n".TestCampaignMail::BANNER, '', $html))
        ->toBe(str_replace('[unsubscribe]', TestCampaignMail::SAMPLE_UNSUBSCRIBE, $compiled->html->html));
});

it('lets a user with the permission send to up to the configured number of addresses, and refuses more', function (): void {
    Mail::fake();
    config(['aether-email-builder.test_send.max_recipients' => 2]);
    $entry = testSendEntry();
    test()->actingAs(testSendUser('aeb-sender', ['access cp', 'view campaigns entries', SendTestEmail::PERMISSION]));

    testSendPost($entry, "one@example.test\nTWO@example.test, one@example.test")->assertOk()->assertJson(['success' => true, 'message' => 'Test email sent to 2 addresses.']);
    Mail::assertSent(TestCampaignMail::class, fn (TestCampaignMail $mail): bool => $mail->hasTo('one@example.test') && ! $mail->hasTo('TWO@example.test'));
    Mail::assertSent(TestCampaignMail::class, fn (TestCampaignMail $mail): bool => $mail->hasTo('TWO@example.test') && ! $mail->hasTo('one@example.test'));

    testSendPost($entry, 'one@example.test, two@example.test, three@example.test')->assertOk()->assertJson(['success' => false, 'message' => 'A test goes to at most 2 addresses.']);
    testSendPost($entry, 'one@example.test, not-an-address')->assertOk()->assertJson(['success' => false, 'message' => 'not-an-address is not an email address.']);
    Mail::assertSentCount(2);
});

it('hides the action from a user without the permission, and refuses a direct request', function (): void {
    Mail::fake();
    $entry = testSendEntry();
    $editor = testSendUser('aeb-editor', ['access cp', 'view campaigns entries']);
    $action = new SendTestEmail;

    expect($action->authorize($editor, $entry))->toBeFalse()
        ->and($action->authorize(testSendUser('aeb-sender', ['access cp', 'view campaigns entries', SendTestEmail::PERMISSION]), $entry))->toBeTrue()
        ->and($action->authorize(testSendUser('aeb-other', ['access cp', 'view pages entries', SendTestEmail::PERMISSION]), $entry))->toBeFalse()
        ->and($action->authorize(testSendUser('aeb-super', super: true), $entry))->toBeTrue()
        ->and($action->authorize('not a user', $entry))->toBeFalse()
        ->and($action->authorize($editor, 'not an entry'))->toBeFalse();

    test()->actingAs($editor);
    testSendPost($entry, 'one@example.test')->assertForbidden();
    Mail::assertNothingSent();
});

it("offers the action on one campaign at a time, with the signed-in user's address filled in", function (): void {
    test()->actingAs(testSendUser('aeb-super', super: true));
    $action = new SendTestEmail;
    $entry = testSendEntry();
    $fields = testSendFields($action)->all()->keys()->all();
    $prepared = testSendFields($action)->preProcess();
    $values = $prepared instanceof Fields ? $prepared->values() : null;
    if (! $values instanceof Illuminate\Support\Collection) {
        throw new RuntimeException('The fields did not preprocess.');
    }

    expect($action->visibleTo($entry))->toBeTrue()
        ->and($action->visibleTo(testSendEntry('pages')))->toBeFalse()
        ->and($action->visibleTo('not an entry'))->toBeFalse()
        ->and($action->visibleToBulk(collect([$entry])))->toBeFalse()
        ->and($action->buttonText())->toBe('Send test')
        ->and(SendTestEmail::title())->toBe('Send test email')
        ->and($fields)->toBe(['recipients'])
        ->and($values->all())->toBe(['recipients' => 'aeb-super@example.test']);
});

it("refuses a test once the user has sent the hour's limit, and sends nothing", function (): void {
    Mail::fake();
    config(['aether-email-builder.test_send.per_hour' => 2]);
    $entry = testSendEntry();
    test()->actingAs(testSendUser('aeb-sender', ['access cp', 'view campaigns entries', SendTestEmail::PERMISSION]));

    testSendPost($entry, 'one@example.test')->assertJson(['success' => true]);
    testSendPost($entry, 'one@example.test')->assertJson(['success' => true]);

    $refused = testSendPost($entry, 'one@example.test')->assertOk()->assertJson(['success' => false]);

    expect($refused->json('message'))->toStartWith('You have sent 2 test emails this hour. Try again in ')->toEndWith(' minutes.');
    Mail::assertSentCount(2);
});

it('saves nothing and leaves the campaign as it was', function (): void {
    Mail::fake();
    Event::fake([EntrySaving::class, EntrySaved::class]);
    $entry = testSendEntry();
    $before = testSendState($entry);
    test()->actingAs(testSendUser('aeb-super', super: true));

    (new SendTestEmail)->run(collect([$entry]), ['recipients' => 'one@example.test']);

    Mail::assertSentCount(1);
    Event::assertNotDispatched(EntrySaving::class);
    Event::assertNotDispatched(EntrySaved::class);
    expect(testSendState($entry))->toBe($before);
});

it('sends nothing for a campaign that does not compile, and says why', function (): void {
    Mail::fake();
    $entry = testSendEntry();
    $entry->blueprint('no_such_template');

    test()->actingAs(testSendUser('aeb-super', super: true));

    expect(fn (): string => (new SendTestEmail)->run(collect([$entry]), ['recipients' => 'one@example.test']))
        ->toThrow(RuntimeException::class, 'The campaign does not compile, so no test was sent: ');
    Mail::assertNothingSent();
});

it('reads the recipients of a field value, refusing an empty or non-text one', function (mixed $value): void {
    expect(fn (): array => SendTestEmail::recipients($value))->toThrow(InvalidArgumentException::class, 'Enter at least one email address.');
})->with([
    'nothing' => [null],
    'blank' => [" ,\n "],
    'a list' => [['one@example.test']],
]);

it('refuses a test-send config value that is not a positive whole number', function (string $key, mixed $value): void {
    config(["aether-email-builder.test_send.{$key}" => $value]);

    expect(fn (): int => $key === 'per_hour' ? SendTestEmail::perHour() : SendTestEmail::maxRecipients())
        ->toThrow(InvalidArgumentException::class, "The `aether-email-builder.test_send.{$key}` config must be a positive whole number.");
})->with([
    'zero recipients' => ['max_recipients', 0],
    'text per hour' => ['per_hour', '10'],
]);

it('registers the test-send permission in its own group', function (): void {
    Permission::boot();
    $permission = Permission::get(SendTestEmail::PERMISSION);

    expect($permission->label())->toBe('Send campaign test emails')
        ->and($permission->group())->toBe('aether_email_builder');
});

it('puts the banner at the start of the email when the campaign has no preheader', function (): void {
    $entry = testSendEntry(preheader: '');
    $compiled = app(CampaignCompiler::class)->compile($entry);
    $html = new TestCampaignMail($compiled, '[unsubscribe]')->htmlPart();

    expect($compiled->html->html)->not->toContain('class="aeb-preheader"')
        ->and($html)->toMatch('/<div role="article"[^>]*>\n'.preg_quote(TestCampaignMail::BANNER, '/').'/')
        ->and(testSendPosition($html, 'Test send.'))->toBeLessThan(testSendPosition($html, 'Saved paragraph'));
});

it('fills a placeholder that the HTML part holds escaped', function (): void {
    config(['aether-email-builder.unsubscribe_placeholder' => '[opt&out]']);
    $compiled = app(CampaignCompiler::class)->compile(testSendEntry());
    $mail = new TestCampaignMail($compiled, '[opt&out]');

    expect($compiled->html->html)->toContain('[opt&amp;out]')
        ->and($mail->htmlPart())->toContain('href="'.TestCampaignMail::SAMPLE_UNSUBSCRIBE.'"')
        ->not->toContain('[opt&amp;out]')->not->toContain('[opt&out]')
        ->and($mail->textPart())->toContain(TestCampaignMail::SAMPLE_UNSUBSCRIBE)->not->toContain('[opt&out]');
});

it('refuses an entry that is not a campaign, even to a user who could test one', function (): void {
    $action = new SendTestEmail;

    expect($action->authorize(testSendUser('aeb-super', super: true), testSendEntry('pages')))->toBeFalse();
});

it('reports a mailer failure plainly, logs it, and does not count it against the hour', function (): void {
    $log = Log::spy();
    Mail::shouldReceive('to')->andThrow(new TransportException('Connection could not be established with host mail.internal.example'));
    $entry = testSendEntry();
    test()->actingAs(testSendUser('aeb-sender', ['access cp', 'view campaigns entries', SendTestEmail::PERMISSION]));

    expect(fn (): string => (new SendTestEmail)->run(collect([$entry]), ['recipients' => 'one@example.test']))
        ->toThrow(RuntimeException::class, "The test could not be sent through the site's mailer. The error is in the site's log.")
        ->and(RateLimiter::attempts('aether-email-builder:test-send:aeb-sender'))->toBe(0);
    $log->shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'A campaign test email could not be sent.' && $context['entry'] === $entry->id());
});

it('says how many tests went when the mailer fails partway, and counts that test', function (): void {
    $log = Log::spy();
    $sent = Mockery::mock(PendingMail::class, static function (MockInterface $mock): void {
        $mock->shouldReceive('send')->once();
    });
    Mail::shouldReceive('to')->with('one@example.test')->once()->andReturn($sent);
    Mail::shouldReceive('to')->with('two@example.test')->once()->andThrow(new TransportException('Connection lost to mail.internal.example'));
    test()->actingAs(testSendUser('aeb-sender', ['access cp', 'view campaigns entries', SendTestEmail::PERMISSION]));

    expect(fn (): string => (new SendTestEmail)->run(collect([testSendEntry()]), ['recipients' => 'one@example.test, two@example.test, three@example.test']))
        ->toThrow(RuntimeException::class, "The test went to the first 1 of 3 addresses, and then the site's mailer failed on two@example.test. The addresses after it were not tried. The error is in the site's log.")
        ->and(RateLimiter::attempts('aether-email-builder:test-send:aeb-sender'))->toBe(1);
    $log->shouldHaveReceived('error')->once();
});

it("puts the banner after the body tag, or first, in HTML without the add-on's wrapper", function (string $html, string $expected): void {
    $campaign = new CompiledCampaign('Subject', '', new CompiledEmail($html), 'Text');

    expect(new TestCampaignMail($campaign, '[unsubscribe]')->htmlPart())->toBe(str_replace('BANNER', TestCampaignMail::BANNER, $expected));
})->with([
    'a body tag' => ['<html><BODY class="x"><p>Hi</p></BODY></html>', "<html><BODY class=\"x\">\nBANNER<p>Hi</p></BODY></html>"],
    'no body tag' => ['<p>Hi</p>', 'BANNER<p>Hi</p>'],
]);

it('mails each merge tag with its sample value, never its placeholder', function (): void {
    config(['mail.default' => 'array']);
    $entry = testSendEntry();
    $entry->data(['title' => 'Spring', 'subject' => 'For {{ first_name }}', 'preheader' => 'Clinic hours', 'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello {{ first_name }}']]]]]);

    test()->actingAs(testSendUser('aeb-super', super: true));

    (new SendTestEmail)->run(collect([$entry]), ['recipients' => 'one@example.test']);

    $transport = Mail::mailer('array')->getSymfonyTransport();
    $sent = $transport instanceof ArrayTransport ? $transport->messages()->first() : null;
    $email = $sent instanceof SentMessage ? $sent->getOriginalMessage() : null;
    if (! $email instanceof Email) {
        throw new RuntimeException('No email was sent.');
    }

    expect($email->getSubject())->toBe('[Test] For Alex')
        ->and((string) $email->getHtmlBody())->toContain('Hello Alex')->not->toContain('%%merge:')
        ->and((string) $email->getTextBody())->toContain('Hello Alex')->not->toContain('%%merge:');
});
