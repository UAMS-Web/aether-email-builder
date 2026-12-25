<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as SendyRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use UAMSWeb\Aether\EmailBuilder\Http\Controllers\SignupController;
use UAMSWeb\Aether\EmailBuilder\Mail\SignupConfirmationMail;
use UAMSWeb\Aether\EmailBuilder\Signup\PendingSignup;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyClient;
use UAMSWeb\Aether\EmailBuilder\Signup\SignupConfirmation;

require_once __DIR__.'/signup-helpers.php';

/**
 * A signup sends a compiled confirmation email and nothing to Sendy; confirming subscribes the address with its consent record, and nothing stores it.
 *
 * @command  vendor/bin/pest tests/Integration/SignupFlowTest.php
 */
beforeEach(function (): void {
    signupConfigure();
    RateLimiter::clear('aether-email-builder-signup:127.0.0.1');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Submit the default form, and return the confirmation email it sent.
 *
 * @param  array<string, mixed>  $overrides  Fields to lay over the default form.
 */
function signupSubmit(array $overrides = []): SignupConfirmationMail
{
    test()->post(route('statamic.aether-email-builder.signup.submit'), signupForm($overrides))->assertOk()->assertSee('Check your email');

    $sent = null;
    Mail::assertSent(SignupConfirmationMail::class, function (SignupConfirmationMail $mail) use (&$sent): bool {
        $sent = $mail;

        return true;
    });

    return $sent instanceof SignupConfirmationMail ? $sent : throw new RuntimeException('No confirmation email was sent.');
}

/**
 * The confirmation link in a confirmation email's HTML part.
 */
function signupConfirmLink(SignupConfirmationMail $mail): string
{
    preg_match('#href="([^"]*/signup/confirm\?token=[^"]+)"#', $mail->htmlPart, $match);

    return html_entity_decode($match[1] ?? throw new RuntimeException('The email has no confirmation link.'));
}

it('mails a compiled confirmation email to the address and sends nothing to Sendy before it is confirmed', function (): void {
    Mail::fake();
    signupFakeSendy();

    $mail = signupSubmit();

    Mail::assertSent(SignupConfirmationMail::class, fn (SignupConfirmationMail $sent): bool => $sent->hasTo('reader@example.org'));
    expect($mail->subjectLine)->toBe(SignupConfirmation::SUBJECT)
        ->and($mail->htmlPart)->toContain('role="article"', 'Confirm subscription', 'Monthly news')
        ->and($mail->textPart)->toContain('Monthly news');
    Http::assertNothingSent();
});

it('confirms only through the page button, then subscribes in Sendy single opt-in with the consent record', function (): void {
    Mail::fake();
    signupFakeSendy();
    Carbon::setTestNow('2026-12-24 10:00:00');
    $mail = signupSubmit(['lists' => ['news', 'events']]);
    $link = signupConfirmLink($mail);

    // Opening the link shows the button and subscribes no one
    $this->get($link)->assertOk()->assertSee('Confirm subscription')->assertSee('Monthly news, Event invitations');
    Http::assertNothingSent();

    Carbon::setTestNow('2026-12-24 11:30:00');
    $this->post(route('statamic.aether-email-builder.signup.confirmed'), ['token' => signupToken($link)])->assertOk()->assertSee('You are subscribed');

    Http::assertSentCount(4);
    foreach (['LIST-NEWS', 'LIST-EVENTS'] as $list) {
        Http::assertSent(fn (SendyRequest $request): bool => $request->url() === SIGNUP_SENDY.'/api/subscribers/subscription-status.php' && $request->data() === ['api_key' => 'test-api-key', 'email' => 'reader@example.org', 'list_id' => $list]);
        Http::assertSent(fn (SendyRequest $request): bool => $request->url() === SIGNUP_SENDY.'/subscribe' && $request->data() === [
            'SignupSubmittedAt' => '2026-12-24T10:00:00+00:00',
            'SignupConfirmedAt' => '2026-12-24T11:30:00+00:00',
            'SignupSite' => 'default',
            'SignupLists' => 'LIST-NEWS,LIST-EVENTS',
            'api_key' => 'test-api-key',
            'email' => 'reader@example.org',
            'list' => $list,
            'name' => 'Pat Reader',
            'ipaddress' => '127.0.0.1',
            'referrer' => 'https://www.example.org/newsletter',
            'silent' => 'true',
            'boolean' => 'true',
        ]);
    }
});

it('fills the confirmation email footer with a signed cancel link instead of the unsubscribe placeholder', function (): void {
    Mail::fake();
    $mail = signupSubmit();

    expect($mail->htmlPart)->not->toContain('[unsubscribe]')->toContain('/signup/cancel?token=')
        ->and($mail->textPart)->not->toContain('[unsubscribe]')->toContain('/signup/cancel?token=');

    preg_match('#(https?://\S+/signup/cancel\?token=\S+)#', $mail->textPart, $match);
    $this->get($match[1] ?? throw new RuntimeException('The text part has no cancel link.'))->assertOk()->assertSee('You will not be subscribed');
});

it('answers a filled-in honeypot as a sent signup and sends nothing', function (): void {
    Mail::fake();
    signupFakeSendy();

    $this->post(route('statamic.aether-email-builder.signup.submit'), signupForm(['aeb_website' => 'https://spam.example']))->assertOk()->assertSee('Check your email');

    Mail::assertNothingSent();
    Http::assertNothingSent();
});

it('refuses an invalid address or a list not on the allow-list, sending nothing', function (array $fields): void {
    Mail::fake();

    $this->post(route('statamic.aether-email-builder.signup.submit'), signupForm($fields))->assertStatus(422)->assertSee('Check the form');

    Mail::assertNothingSent();
})->with([
    'invalid address' => [['email' => 'not-an-address']],
    'unknown list' => [['lists' => ['news', 'staff-only']]],
    'no list' => [['lists' => []]],
]);

it('refuses more submissions from one IP address than the limit allows', function (): void {
    Mail::fake();
    signupConfigure(['per_minute' => 2]);

    $this->post(route('statamic.aether-email-builder.signup.submit'), signupForm())->assertOk();
    $this->post(route('statamic.aether-email-builder.signup.submit'), signupForm())->assertOk();
    $this->post(route('statamic.aether-email-builder.signup.submit'), signupForm())->assertStatus(429);

    Mail::assertSentCount(2);
});

it('refuses a signup while Sendy is not configured', function (): void {
    Mail::fake();
    signupConfigure(['sendy_api_key' => null]);

    $this->post(route('statamic.aether-email-builder.signup.submit'), signupForm())->assertStatus(503);

    Mail::assertNothingSent();
});

it('refuses a changed, expired or misused confirmation link with a branded page', function (): void {
    Mail::fake();
    signupFakeSendy();
    config(['aether-email-builder.brand.default' => ['parent_name' => 'Example Health System']]);
    $token = signupToken(signupConfirmLink(signupSubmit()));

    $this->post(route('statamic.aether-email-builder.signup.confirmed'), ['token' => substr($token, 0, -4).'AAAA'])->assertStatus(403)->assertSee('This link does not work')->assertSee('Example Health System');
    $this->post(route('statamic.aether-email-builder.signup.confirmed'), ['token' => signupToken(signupLinks()->preferences('reader@example.org', 'default'))])->assertStatus(403);
    $this->get(route('statamic.aether-email-builder.signup.confirm'))->assertStatus(403);

    Carbon::setTestNow(Carbon::now()->addHours(49));
    $this->post(route('statamic.aether-email-builder.signup.confirmed'), ['token' => $token])->assertStatus(410)->assertSee('This link has expired');

    Http::assertNothingSent();
});

it('says so on a branded page, and logs without the address, when Sendy refuses a confirmed signup', function (): void {
    Mail::fake();
    Http::fake(['*' => Http::response('Invalid list ID.')]);
    $log = Log::spy();
    $token = signupToken(signupConfirmLink(signupSubmit()));

    $this->post(route('statamic.aether-email-builder.signup.confirmed'), ['token' => $token])->assertStatus(502)->assertSee('We could not finish your signup');

    $log->shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), 'reader@example.org'));
});

it('stores the address nowhere: no file, session value or log line holds it at any step', function (): void {
    $address = 'unique-'.bin2hex(random_bytes(6)).'@example.org';
    Mail::fake();
    signupFakeSendy();
    $logged = [];
    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.json_encode($event->context);
    });

    // Submit, open the link and confirm
    $link = signupConfirmLink(signupSubmit(['email' => $address]));
    $this->get($link)->assertOk();
    $this->post(route('statamic.aether-email-builder.signup.confirmed'), ['token' => signupToken($link)])->assertOk();

    // The address went to the mailer and to Sendy, and was written nowhere
    $holding = array_filter(signupStoredFiles(), fn (string $path): bool => str_contains((string) file_get_contents($path), $address));
    expect($holding)->toBe([])
        ->and(json_encode(session()->all()))->not->toContain($address)
        ->and(implode("\n", $logged))->not->toContain($address);
    Http::assertSent(fn (SendyRequest $request): bool => ($request->data()['email'] ?? null) === $address);
});

it('logs a failed confirmation email by its class only, since a mail error can quote the address', function (): void {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('550 rejected for reader@example.org'));
    $log = Log::spy();

    $this->post(route('statamic.aether-email-builder.signup.submit'), signupForm())->assertStatus(503)->assertSee('We could not send the email');

    $log->shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), 'reader@example.org'));
});

it('reads a pending signup back from its token data, and refuses data that is not one', function (): void {
    $signup = new PendingSignup('a@example.org', '', ['news'], 'default', '', '127.0.0.1', '2026-12-24T10:00:00+00:00');

    expect(PendingSignup::fromArray($signup->toArray()))->toEqual($signup)
        ->and(fn (): PendingSignup => PendingSignup::fromArray([...$signup->toArray(), 'lists' => []]))->toThrow(InvalidArgumentException::class)
        ->and(fn (): PendingSignup => PendingSignup::fromArray([...$signup->toArray(), 'email' => null]))->toThrow(InvalidArgumentException::class);
});

/**
 * Every file under the storage directory, which is where a Statamic site writes.
 *
 * @return list<string>
 */
function signupStoredFiles(): array
{
    return array_values(array_map(fn (SplFileInfo $file): string => $file->getPathname(), File::allFiles(storage_path())));
}

/**
 * Fake Sendy with a status and a subscription answer for each list.
 *
 * @param  array<string, array{0: string, 1: string}>  $answers  The status answer and the subscription answer, by list ID.
 */
function signupFakeAnswers(array $answers): void
{
    Http::fake(function (SendyRequest $request) use ($answers) {
        $data = $request->data();
        $list = $data['list_id'] ?? $data['list'] ?? null;
        [$status, $subscribe] = is_string($list) && isset($answers[$list]) ? $answers[$list] : ['Email does not exist in list', '1'];

        return Http::response(str_ends_with($request->url(), '/subscription-status.php') ? $status : $subscribe);
    });
}

it('says an address Sendy blocks cannot be subscribed, tries no subscription, and logs no error', function (string $status): void {
    Mail::fake();
    signupFakeAnswers(['LIST-NEWS' => [$status, '1']]);
    $log = Log::spy();
    $token = signupToken(signupConfirmLink(signupSubmit()));

    $page = $this->post(route('statamic.aether-email-builder.signup.confirmed'), ['token' => $token])->assertOk()
        ->assertSee('Your address cannot be subscribed to Monthly news')
        ->assertSee('Contact us if you think this is a mistake.');

    expect((string) $page->getContent())->not->toContain('Use the link in your email again later.');

    Http::assertNotSent(fn (SendyRequest $request): bool => str_ends_with($request->url(), '/subscribe'));
    $log->shouldNotHaveReceived('error');
})->with(SendyClient::BLOCKED_STATUSES);

it('says an address Sendy refuses at subscription cannot be subscribed, and logs no error', function (string $answer): void {
    Mail::fake();
    signupFakeAnswers(['LIST-NEWS' => ['Email does not exist in list', $answer]]);
    $log = Log::spy();
    $token = signupToken(signupConfirmLink(signupSubmit()));

    $page = $this->post(route('statamic.aether-email-builder.signup.confirmed'), ['token' => $token])->assertOk()
        ->assertSee('Your address cannot be subscribed')
        ->assertSee('Contact us if you think this is a mistake.');

    expect((string) $page->getContent())->not->toContain('Use the link in your email again later.');

    $log->shouldNotHaveReceived('error');
})->with(['Bounced email address.', 'Email is suppressed.', 'Invalid email address.']);

it('names the lists joined when the address is refused on another', function (): void {
    Mail::fake();
    signupFakeAnswers(['LIST-EVENTS' => ['Complained', '1']]);
    $token = signupToken(signupConfirmLink(signupSubmit(['lists' => ['news', 'events']])));

    $this->post(route('statamic.aether-email-builder.signup.confirmed'), ['token' => $token])->assertOk()
        ->assertSee('You will now receive Monthly news.')
        ->assertSee('Your address cannot be subscribed to Event invitations')
        ->assertSee('Manage your subscriptions');
});

it('names the lists joined before a failure on our side, and logs the failure', function (): void {
    Mail::fake();
    signupFakeAnswers(['LIST-EVENTS' => ['Email does not exist in list', 'Invalid list ID.']]);
    $log = Log::spy();
    $token = signupToken(signupConfirmLink(signupSubmit(['lists' => ['news', 'events']])));

    $this->post(route('statamic.aether-email-builder.signup.confirmed'), ['token' => $token])->assertStatus(502)
        ->assertSee('You are subscribed to Monthly news.')
        ->assertSee('Use the link in your email again later.');

    $log->shouldHaveReceived('error')->once();
});

it('limits confirmation emails to one address whatever the IP address, answering as sent, under a key that holds no address', function (): void {
    Mail::fake();
    signupConfigure(['per_minute' => 100, 'per_recipient' => 2]);
    $submit = fn (string $ip, string $email): string => (string) $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->post(route('statamic.aether-email-builder.signup.submit'), signupForm(['email' => $email]))->assertOk()->getContent();

    $submit('192.0.2.1', 'reader@example.org');
    $submit('192.0.2.2', 'Reader@Example.org');
    $page = $submit('192.0.2.3', 'reader@example.org');
    $submit('192.0.2.4', 'other@example.org');

    $key = SignupController::recipientKey('reader@example.org');
    expect($page)->toContain('Check your email')
        ->and($key)->toBe(hash_hmac('sha256', 'reader@example.org', config()->string('app.key')))
        ->and(RateLimiter::attempts('aether-email-builder-signup-recipient:'.$key))->toBe(2);
    Mail::assertSentCount(3);
    Mail::assertSent(SignupConfirmationMail::class, fn (SignupConfirmationMail $mail): bool => $mail->hasTo('other@example.org'));
});

it('refuses to key the per-address limit without an application key, rather than under an empty one', function (): void {
    config(['app.key' => '']);

    expect(fn (): string => SignupController::recipientKey('reader@example.org'))->toThrow(RuntimeException::class, 'app.key');
});
