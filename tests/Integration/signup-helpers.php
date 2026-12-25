<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\EmailBuilder\Signup\SignupSettings;
use UAMSWeb\Aether\EmailBuilder\Signup\SubscriberLinks;

/*
 * Helpers shared by the signup tests: the configuration they run under, a faked Sendy and
 * the signed links a test needs.
 */

/**
 * The Sendy installation the tests configure.
 */
const SIGNUP_SENDY = 'https://sendy.example.test';

/**
 * Configure signup with two lists and Sendy, and let the settings be read afresh.
 *
 * @param  array<string, mixed>  $overrides  Signup settings to lay over the defaults.
 */
function signupConfigure(array $overrides = []): void
{
    config(['aether-email-builder.signup' => [
        'sendy_url' => SIGNUP_SENDY.'/',
        'sendy_api_key' => 'test-api-key',
        'lists' => [
            'news' => ['id' => 'LIST-NEWS', 'label' => 'Monthly news'],
            'events' => ['id' => 'LIST-EVENTS', 'label' => 'Event invitations'],
        ],
        'template' => 'newsletter',
        'confirm_hours' => 48,
        'link_days' => 365,
        'honeypot' => 'aeb_website',
        'per_minute' => 5,
        'consent_fields' => [
            'submitted_at' => 'SignupSubmittedAt',
            'confirmed_at' => 'SignupConfirmedAt',
            'site' => 'SignupSite',
            'lists' => 'SignupLists',
        ],
        ...$overrides,
    ]]);
    app()->forgetInstance(SignupSettings::class);
}

/**
 * Fake Sendy: success for a subscribe or an unsubscribe, and the given status for each list.
 *
 * @param  array<string, string>  $statuses  Sendy's status answer by list ID; a list not named answers `Email does not exist in list`.
 */
function signupFakeSendy(array $statuses = []): void
{
    Http::fake(function (Request $request) use ($statuses) {
        if (str_ends_with($request->url(), '/api/subscribers/subscription-status.php')) {
            $list = $request->data()['list_id'] ?? null;

            return Http::response(is_string($list) && isset($statuses[$list]) ? $statuses[$list] : 'Email does not exist in list');
        }

        return Http::response('1');
    });
}

/**
 * Fake Sendy with a status and a subscription answer for each list.
 *
 * @param  array<string, array{0: string, 1: string}>  $answers  The status answer and the subscription answer, by list ID.
 */
function signupFakeAnswers(array $answers): void
{
    Http::fake(function (Request $request) use ($answers) {
        $data = $request->data();
        $list = $data['list_id'] ?? $data['list'] ?? null;
        [$status, $subscribe] = is_string($list) && isset($answers[$list]) ? $answers[$list] : ['Email does not exist in list', '1'];

        return Http::response(str_ends_with($request->url(), '/subscription-status.php') ? $status : $subscribe);
    });
}

/**
 * The signed links, as the application builds them.
 */
function signupLinks(): SubscriberLinks
{
    return app(SubscriberLinks::class);
}

/**
 * The form a visitor submits, with an address and the news list.
 *
 * @param  array<array-key, mixed>  $overrides  Fields to lay over the defaults.
 * @return array<array-key, mixed>
 */
function signupForm(array $overrides = []): array
{
    return [
        'email' => 'reader@example.org',
        'name' => 'Pat Reader',
        'lists' => ['news'],
        'site' => 'default',
        'source' => 'https://www.example.org/newsletter',
        'aeb_website' => '',
        ...$overrides,
    ];
}

/**
 * The query string's token of a signed link.
 */
function signupToken(string $url): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return is_string($query['token'] ?? null) ? $query['token'] : '';
}
