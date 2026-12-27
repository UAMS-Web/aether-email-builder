<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\Request as SendyRequest;
use Illuminate\Http\Response;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Antlers;
use Statamic\StaticCaching\Replacers\CsrfTokenReplacer;

require_once __DIR__.'/signup-helpers.php';

/**
 * The preference center and unsubscribe landings, reached by signed links, and the form tag that starts a signup.
 *
 * @command  vendor/bin/pest tests/Integration/SubscriberPagesTest.php
 */
beforeEach(function (): void {
    signupConfigure();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('unsubscribes at once on a one-click POST that carries nothing but the signed link', function (): void {
    signupFakeSendy();
    $link = signupLinks()->unsubscribe('reader@example.org', 'default', ['news']);

    $this->post($link, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('You are unsubscribed')->assertSee('Monthly news');

    Http::assertSentCount(1);
    Http::assertSent(fn (SendyRequest $request): bool => $request->url() === SIGNUP_SENDY.'/unsubscribe' && $request->data() === ['email' => 'reader@example.org', 'list' => 'LIST-NEWS', 'boolean' => 'true']);
});

it('runs the signed-link routes with no session and no form token, while the form submission keeps both', function (string $name, bool $signed): void {
    $route = Route::getRoutes()->getByName($name) ?? throw new RuntimeException("The route {$name} is not registered.");
    $middleware = Route::gatherRouteMiddleware($route);

    expect(in_array(StartSession::class, $middleware, true))->toBe(! $signed)
        ->and(in_array(PreventRequestForgery::class, $middleware, true))->toBe(! $signed);
})->with([
    'the form submission' => ['statamic.aether-email-builder.signup.submit', false],
    'the confirmation page' => ['statamic.aether-email-builder.signup.confirm', true],
    'the confirmation' => ['statamic.aether-email-builder.signup.confirmed', true],
    'the cancellation' => ['statamic.aether-email-builder.signup.cancel', true],
    'the preference center' => ['statamic.aether-email-builder.signup.preferences', true],
    'its update' => ['statamic.aether-email-builder.signup.preferences.update', true],
    'the unsubscribe page' => ['statamic.aether-email-builder.signup.unsubscribe', true],
    'the one-click unsubscribe' => ['statamic.aether-email-builder.signup.unsubscribed', true],
]);

it('sets no session cookie on opening a signed link, so no session holds the link', function (): void {
    signupFakeSendy(['LIST-NEWS' => 'Subscribed']);

    $response = $this->get(signupLinks()->preferences('reader@example.org', 'default'))->assertOk();

    expect(collect($response->headers->getCookies())->map->getName()->all())->not->toContain(config('session.cookie'));
});

it('refuses an unsubscribe link naming a list no longer configured, rather than reporting an unsubscribe', function (): void {
    signupFakeSendy();
    $link = signupLinks()->unsubscribe('reader@example.org', 'default', ['news', 'retired']);

    $this->post($link)->assertStatus(409)->assertSee('We could not unsubscribe you')->assertSee('This link names a list we no longer have.');

    Http::assertNothingSent();
});

it("builds the emails' links on the configured address, never the request's host", function (): void {
    config(['app.url' => 'https://www.example.test']);
    $this->get('http://evil.example/');

    expect(signupLinks()->preferences('reader@example.org', 'default'))->toStartWith('https://www.example.test/!/aether-email-builder/preferences?token=');
});

it('shows an unsubscribe page on opening the link, whose button posts to it, without unsubscribing', function (): void {
    signupFakeSendy();
    $link = signupLinks()->unsubscribe('reader@example.org', 'default', ['news']);

    $this->get($link)->assertOk()->assertSee('Stop receiving Monthly news')->assertSee('/unsubscribe?token=', false)->assertSee('<form method="post" action="', false);

    Http::assertNothingSent();
});

it('shows every allowed list in the preference center, ticked where the address is subscribed', function (): void {
    signupFakeSendy(['LIST-NEWS' => 'Subscribed', 'LIST-EVENTS' => 'Unsubscribed']);

    $page = $this->get(signupLinks()->preferences('reader@example.org', 'default'))->assertOk()->getContent();

    expect($page)->toMatch('/value="news" checked/')->toContain('Event invitations')->not->toMatch('/value="events" checked/');
});

it('joins the lists ticked and leaves the lists unticked, recording the join as consent', function (): void {
    signupFakeSendy(['LIST-NEWS' => 'Subscribed', 'LIST-EVENTS' => 'Email does not exist in list']);
    Carbon::setTestNow('2026-12-24 12:00:00');
    $token = signupToken(signupLinks()->preferences('reader@example.org', 'default'));

    $this->post(route('statamic.aether-email-builder.signup.preferences.update'), ['token' => $token, 'lists' => ['events']])->assertOk()->assertSee('Your subscriptions are saved.');

    Http::assertSent(fn (SendyRequest $request): bool => $request->url() === SIGNUP_SENDY.'/unsubscribe' && $request['list'] === 'LIST-NEWS');
    Http::assertSent(fn (SendyRequest $request): bool => $request->url() === SIGNUP_SENDY.'/subscribe' && $request['list'] === 'LIST-EVENTS'
        && $request['silent'] === 'true' && $request['SignupConfirmedAt'] === '2026-12-24T12:00:00+00:00' && $request['SignupSite'] === 'default');
});

it('leaves a bounced or complained list alone, and offers it disabled', function (): void {
    signupFakeSendy(['LIST-NEWS' => 'Bounced', 'LIST-EVENTS' => 'Subscribed']);
    $link = signupLinks()->preferences('reader@example.org', 'default');

    expect($this->get($link)->getContent())->toMatch('/value="news"\s+disabled/');
    $this->post(route('statamic.aether-email-builder.signup.preferences.update'), ['token' => signupToken($link), 'lists' => ['news', 'events']])->assertOk();

    Http::assertNotSent(fn (SendyRequest $request): bool => ! str_ends_with($request->url(), 'subscription-status.php'));
});

it('names a list Sendy refuses the address on, saves the other changes, and logs nothing', function (string $answer): void {
    signupFakeAnswers(['LIST-NEWS' => ['Email does not exist in list', $answer], 'LIST-EVENTS' => ['Subscribed', '1']]);
    $log = Log::spy();
    $token = signupToken(signupLinks()->preferences('reader@example.org', 'default'));

    $page = $this->post(route('statamic.aether-email-builder.signup.preferences.update'), ['token' => $token, 'lists' => ['news']])->assertOk()
        ->assertSee('Your subscriptions are saved.')
        ->assertSee('This address cannot join Monthly news:')
        ->assertSee('Contact us if you think this is a mistake.');

    expect((string) $page->getContent())->not->toContain('Try again later.')->not->toContain('Event invitations:');
    Http::assertSent(fn (SendyRequest $request): bool => $request->url() === SIGNUP_SENDY.'/unsubscribe' && $request['list'] === 'LIST-EVENTS');
    $log->shouldNotHaveReceived('error');
})->with(['Bounced email address.', 'Email is suppressed.', 'Invalid email address.']);

it('names every refused list, and joins the lists that are not refused', function (): void {
    signupConfigure(['lists' => ['news' => ['id' => 'LIST-NEWS', 'label' => 'Monthly news'], 'events' => ['id' => 'LIST-EVENTS', 'label' => 'Event invitations'], 'alerts' => ['id' => 'LIST-ALERTS', 'label' => 'Alerts']]]);
    signupFakeAnswers(['LIST-NEWS' => ['Email does not exist in list', 'Email is suppressed.'], 'LIST-ALERTS' => ['Email does not exist in list', 'Bounced email address.']]);
    $token = signupToken(signupLinks()->preferences('reader@example.org', 'default'));

    $this->post(route('statamic.aether-email-builder.signup.preferences.update'), ['token' => $token, 'lists' => ['news', 'events', 'alerts']])->assertOk()
        ->assertSee('This address cannot join Monthly news, Alerts:');

    Http::assertSent(fn (SendyRequest $request): bool => $request->url() === SIGNUP_SENDY.'/subscribe' && $request['list'] === 'LIST-EVENTS');
});

it('still logs and answers 502 when Sendy fails on our side during a save', function (): void {
    signupFakeAnswers(['LIST-NEWS' => ['Email does not exist in list', 'Invalid list ID.']]);
    $log = Log::spy();
    $token = signupToken(signupLinks()->preferences('reader@example.org', 'default'));

    $page = $this->post(route('statamic.aether-email-builder.signup.preferences.update'), ['token' => $token, 'lists' => ['news']])->assertStatus(502)
        ->assertSee('Try again later.');

    expect((string) $page->getContent())->not->toContain('cannot join');
    $log->shouldHaveReceived('error')->once();
});

it("renders the pages in the sending site's brand, with the parent entity's lockup", function (): void {
    signupFakeSendy();
    config(['aether-email-builder.brand.default' => [
        'logo_url' => 'https://cdn.example.org/clinic.png',
        'logo_alt' => 'Example Clinic',
        'parent_name' => 'Example Health System',
        'parent_logo_url' => 'https://cdn.example.org/parent.png',
        'postal_address' => ['1 Main Street', 'Little Rock, AR 72205'],
    ]]);

    foreach ([signupLinks()->preferences('reader@example.org', 'default'), signupLinks()->unsubscribe('reader@example.org', 'default', ['news']), signupLinks()->cancel('default')] as $link) {
        $this->get($link)->assertOk()
            ->assertSee('<img src="https://cdn.example.org/clinic.png" alt="Example Clinic">', false)
            ->assertSee('<img src="https://cdn.example.org/parent.png" alt="Example Health System">', false)
            ->assertSee('1 Main Street<br>Little Rock, AR 72205', false);
    }
});

it('leaves the logo without alternative text when the site has none of its own, since the name stands under it', function (): void {
    signupFakeSendy();
    config(['aether-email-builder.brand.default' => ['logo_url' => 'https://cdn.example.org/clinic.png']]);

    $this->get(signupLinks()->preferences('reader@example.org', 'default'))->assertOk()
        ->assertSee('<img src="https://cdn.example.org/clinic.png" alt="">', false)
        ->assertSee('<p class="aeb-site-name">Laravel</p>', false);
});

it('refuses a changed, expired or misused preference or unsubscribe link with a branded page', function (): void {
    signupFakeSendy();
    $preferences = signupLinks()->preferences('reader@example.org', 'default');
    $unsubscribe = signupLinks()->unsubscribe('reader@example.org', 'default', ['news']);

    $this->get($preferences.'x')->assertStatus(403)->assertSee('This link does not work');
    $this->post(route('statamic.aether-email-builder.signup.unsubscribed', ['token' => signupToken($preferences)]))->assertStatus(403);
    $this->get(route('statamic.aether-email-builder.signup.unsubscribe', ['token' => signupToken(signupLinks()->cancel('default'))]))->assertStatus(403);

    Carbon::setTestNow(Carbon::now()->addDays(366));
    $this->post($unsubscribe)->assertStatus(410)->assertSee('This link has expired');
    $this->get($preferences)->assertStatus(410);

    Http::assertNothingSent();
});

// A template is trusted Antlers; parsed as user data (the default), every tag not on Statamic's
// safe list renders nothing, so these tests parse as a template does
it('renders a form posting the lists, the site, the page and an empty honeypot', function (): void {
    session()->regenerateToken();
    $html = (string) Antlers::parse('{{ campaigns:form lists="news|events" button="Join" }}', [], true);

    expect($html)->toContain('action="'.route('statamic.aether-email-builder.signup.submit').'"')
        ->toContain('name="_token" value="'.csrf_token().'"')
        ->toContain('name="lists[]" value="news"', 'name="lists[]" value="events"', 'name="site" value="default"')
        ->toContain('name="aeb_website" value="" tabindex="-1"', '<label for="', 'type="email"', '>Join</button>');
});

it('refuses a form naming no list, or a list not on the allow-list', function (string $tag): void {
    expect(fn (): string => (string) Antlers::parse($tag, [], true))->toThrow(InvalidArgumentException::class);
})->with([
    'no list' => ['{{ campaigns:form }}'],
    'unknown list' => ['{{ campaigns:form lists="news|staff-only" }}'],
]);

it('keeps the form token fresh on a statically cached page, as Statamic does for its own forms', function (): void {
    session()->regenerateToken();
    $html = (string) Antlers::parse('{{ campaigns:form lists="news" }}', [], true);
    $replacer = new CsrfTokenReplacer;

    // Caching swaps the token for Statamic's placeholder, and serving the cached page puts the current token back
    $cached = new Response($html);
    $replacer->prepareResponseToCache($cached, new Response($html));
    expect($cached->getContent())->not->toContain(csrf_token())->toContain(CsrfTokenReplacer::REPLACEMENT);

    session()->regenerateToken();
    $served = new Response((string) $cached->getContent());
    $replacer->replaceInCachedResponse($served);
    expect($served->getContent())->toContain('name="_token" value="'.csrf_token().'"');
});
