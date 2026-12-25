<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as SendyRequest;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyClient;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyException;
use UAMSWeb\Aether\EmailBuilder\Signup\SignupSettings;

/**
 * The Sendy client reads Sendy's plain-text answers, and the signup settings are checked as they are read.
 *
 * @command  vendor/bin/pest tests/Integration/SendyClientTest.php
 */

/**
 * A client of a faked Sendy that answers every request with one body and status.
 */
function sendyAnswering(string $body, int $status = 200): SendyClient
{
    // A fresh factory per answer: `Http::fake()` adds stubs behind the earlier ones, so a second
    // answer faked on the same factory would never be the one returned
    Http::swap(new Factory);
    Http::fake(['*' => Http::response($body, $status)]);

    return new SendyClient(app(Factory::class), 'https://sendy.example.test', 'key');
}

it("takes Sendy's success, and an address already on the list, as a subscription", function (string $answer): void {
    sendyAnswering($answer)->subscribe('a@example.org', 'LIST', 'A', ['api_key' => 'forged']);

    Http::assertSent(fn (SendyRequest $request): bool => $request['api_key'] === 'key' && $request['silent'] === 'true');
})->with(['1', 'true', 'Already subscribed.']);

it("raises Sendy's refusal of a subscription, naming the list and never the address", function (): void {
    expect(fn () => sendyAnswering('Email is suppressed.')->subscribe('a@example.org', 'LIST'))
        ->toThrow(fn (SendyException $exception) => expect($exception->getMessage())->toContain('LIST', 'Email is suppressed.')->not->toContain('a@example.org'));
});

it('takes an address not on the list as unsubscribed, and raises any other refusal', function (): void {
    sendyAnswering('Email does not exist.')->unsubscribe('a@example.org', 'LIST');

    expect(fn () => sendyAnswering('Some fields are missing.')->unsubscribe('a@example.org', 'LIST'))->toThrow(SendyException::class);
});

it('reads each status Sendy names, and an address not on the list as not subscribed', function (string $answer, string $status): void {
    expect(sendyAnswering($answer)->status('a@example.org', 'LIST'))->toBe($status);
})->with([
    ['Subscribed', 'Subscribed'],
    ['Unsubscribed', 'Unsubscribed'],
    ['Unconfirmed', 'Unconfirmed'],
    ['Bounced', 'Bounced'],
    ['Soft bounced', 'Soft bounced'],
    ['Complained', 'Complained'],
    ['Email does not exist in list', 'Not subscribed'],
]);

it('raises an unknown status answer, an HTTP error and an unreachable Sendy', function (): void {
    expect(fn (): string => sendyAnswering('Invalid API key')->status('a@example.org', 'LIST'))->toThrow(SendyException::class)
        ->and(fn () => sendyAnswering('down', 500)->unsubscribe('a@example.org', 'LIST'))->toThrow(SendyException::class, 'HTTP 500');

    Http::fake(fn (): never => throw new ConnectionException('timed out'));
    expect(fn () => new SendyClient(app(Factory::class), 'https://sendy.example.test', 'key')->unsubscribe('a@example.org', 'LIST'))
        ->toThrow(SendyException::class, 'could not be reached');
});

it("reads the signup settings, trimming text and the address's trailing slash, and leaving out a consent part set to null", function (): void {
    $settings = SignupSettings::fromConfig([
        'sendy_url' => ' https://sendy.example.test/ ',
        'sendy_api_key' => 'key',
        'lists' => ['news' => ['id' => ' L1 '], 'events' => ['id' => 'L2', 'label' => 'Events']],
        'consent_fields' => ['site' => 'Site', 'lists' => null],
    ]);

    expect($settings->sendyUrl)->toBe('https://sendy.example.test')
        ->and($settings->isConfigured())->toBeTrue()
        ->and($settings->lists)->toBe(['news' => ['id' => 'L1', 'label' => 'news'], 'events' => ['id' => 'L2', 'label' => 'Events']])
        ->and($settings->consentRecord(['site' => 'default', 'lists' => 'L1']))->toBe(['Site' => 'default'])
        ->and($settings->confirmHours)->toBe(48)
        ->and(SignupSettings::fromConfig(null)->isConfigured())->toBeFalse();
});

it('refuses a malformed signup setting, naming it', function (array $config, string $named): void {
    expect(fn (): SignupSettings => SignupSettings::fromConfig($config))->toThrow(InvalidArgumentException::class, $named);
})->with([
    'address not text' => [['sendy_url' => 5], 'sendy_url'],
    'lists not a list' => [['lists' => 'news'], 'signup.lists'],
    'list without an id' => [['lists' => ['news' => ['label' => 'News']]], "'news'"],
    'zero hours' => [['confirm_hours' => 0], 'confirm_hours'],
    'consent field not text' => [['consent_fields' => ['site' => 3]], "'site'"],
]);
