<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use RuntimeException;
use Statamic\Facades\Site as Sites;
use Statamic\Sites\Site;
use Throwable;
use UAMSWeb\Aether\EmailBuilder\Signup\InvalidLink;
use UAMSWeb\Aether\EmailBuilder\Signup\PendingSignup;
use UAMSWeb\Aether\EmailBuilder\Signup\PublicBrand;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyClient;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyException;
use UAMSWeb\Aether\EmailBuilder\Signup\SignedLinks;
use UAMSWeb\Aether\EmailBuilder\Signup\SignupConfirmation;
use UAMSWeb\Aether\EmailBuilder\Signup\SignupSettings;
use UAMSWeb\Aether\EmailBuilder\Signup\SubscriberLinks;

/**
 * The signup form's submission and its double opt-in.
 *
 * A submission mails a confirmation email and stores nothing: the address and the consent
 * record travel only inside the confirmation link's sealed token. Following that link and
 * pressing Confirm subscribes the address in Sendy, with the consent record. Before that,
 * nothing reaches Sendy, so an unconfirmed address cannot receive a campaign.
 */
final class SignupController extends PublicPageController
{
    /**
     * The controller.
     *
     * @param  PublicBrand  $brands  Resolves the sending site's brand.
     * @param  SignupSettings  $settings  The signup settings.
     * @param  SignedLinks  $signed  Opens the signed links.
     * @param  SubscriberLinks  $links  Builds the signed links.
     */
    public function __construct(
        PublicBrand $brands,
        private readonly SignupSettings $settings,
        private readonly SignedLinks $signed,
        private readonly SubscriberLinks $links,
    ) {
        parent::__construct($brands);
    }

    /**
     * Take a form submission and mail its confirmation email.
     *
     * A filled-in honeypot is answered exactly as a real submission is, and sends nothing.
     */
    public function submit(Request $request, SignupConfirmation $confirmation): Response
    {
        $site = self::siteHandle($request->input('site'));

        // Refuse a signup while Sendy is not configured, and more submissions from one address than the limit
        if (! $this->settings->isConfigured()) {
            return $this->message($site, 'Signup is not available', ['This signup form is not working right now. Try again later.'], 503);
        }

        $key = 'aether-email-builder-signup:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, $this->settings->perMinute)) {
            return $this->message($site, 'Too many attempts', ['Wait a minute, then try again.'], 429);
        }

        RateLimiter::hit($key, 60);

        // Answer a honeypot submission as a sent one, and send nothing
        $sent = $this->message($site, 'Check your email', ['We sent a confirmation email to the address you gave. Open it and confirm to start receiving email from us. Until you do, you will get nothing.']);
        $honeypot = $request->input($this->settings->honeypot);
        if (is_string($honeypot) && trim($honeypot) !== '') {
            return $sent;
        }

        // Check the address and the lists, which must all be on the allow-list
        $source = self::sourceUrl($request);
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'string', 'max:254', 'email:rfc'],
            'name' => ['nullable', 'string', 'max:200'],
            'lists' => ['required', 'array', 'min:1'],
            'lists.*' => ['required', 'string', fn (string $attribute, mixed $value, \Closure $fail) => is_string($value) && $this->settings->hasList($value) ? null : $fail('unknown list')],
        ]);
        if ($validator->fails()) {
            return $this->message($site, 'Check the form', ['Enter a valid email address and choose at least one list.'], 422, $source === '' ? null : ['url' => $source, 'label' => 'Back to the form']);
        }

        // Answer more valid signup attempts for one address than its hourly limit as a sent one, and send
        // nothing, so changing IP addresses cannot flood a recipient and the page says nothing about the address
        $email = $request->string('email')->trim()->value();
        $recipient = 'aether-email-builder-signup-recipient:'.self::recipientKey($email);
        if (RateLimiter::tooManyAttempts($recipient, $this->settings->perRecipient)) {
            return $sent;
        }

        RateLimiter::hit($recipient, 3600);

        /** @var list<string> $lists */
        $lists = array_values(array_unique(array_filter((array) $request->input('lists'), is_string(...))));
        $name = $request->input('name');
        $signup = new PendingSignup(
            $email,
            is_string($name) ? trim($name) : '',
            $lists,
            $site,
            $source,
            (string) $request->ip(),
            Carbon::now()->toIso8601String(),
        );

        // Compile the confirmation email outside the mail guard, so a configuration error is
        // reported as itself rather than as a failed send
        $mail = $confirmation->mail($signup);

        // Mail it. A failure is logged by its class only: a mail transport's message can quote
        // the recipient, and a log line is a stored copy of the address
        try {
            Mail::to($signup->email)->send($mail);
        } catch (Throwable $throwable) {
            Log::error('A signup confirmation email could not be sent.', ['site' => $site, 'lists' => $lists, 'exception' => $throwable::class]);

            return $this->message($site, 'We could not send the email', ['Something went wrong sending your confirmation email. Try again later.'], 503);
        }

        return $sent;
    }

    /**
     * Show the confirmation page of a confirmation link, whose button confirms.
     *
     * Following the link does not subscribe by itself, so a mail scanner that opens every
     * link cannot confirm an address its owner never confirmed.
     */
    public function show(Request $request): Response
    {
        try {
            $signup = PendingSignup::fromArray($this->signed->open(SignedLinks::CONFIRM, $request->query('token')));
        } catch (InvalidLink $invalidLink) {
            return $this->refused($invalidLink);
        } catch (InvalidArgumentException) {
            return $this->refused(InvalidLink::tampered());
        }

        return $this->page('confirm', $signup->site, [
            'token' => $request->string('token')->value(),
            'lists' => $this->labels($signup->lists),
        ]);
    }

    /**
     * Confirm a signup: subscribe the address to its lists in Sendy, with the consent record.
     */
    public function confirm(Request $request, SendyClient $sendy): Response
    {
        try {
            $signup = PendingSignup::fromArray($this->signed->open(SignedLinks::CONFIRM, $request->input('token')));
        } catch (InvalidLink $invalidLink) {
            return $this->refused($invalidLink);
        } catch (InvalidArgumentException) {
            return $this->refused(InvalidLink::tampered());
        }

        if (! $this->settings->isConfigured()) {
            return $this->message($signup->site, 'Signup is not available', ['We cannot confirm subscriptions right now. Use the link in your email again later.'], 503);
        }

        // Subscribe to each list still on the allow-list
        $lists = array_values(array_filter($signup->lists, $this->settings->hasList(...)));
        if ($lists === []) {
            return $this->message($signup->site, 'This list is closed', ['The list you signed up for no longer takes subscribers.'], 410);
        }

        $ids = array_map(fn (string $handle): string => $this->settings->lists[$handle]['id'], $lists);
        $fields = $this->settings->consentRecord([
            'submitted_at' => $signup->submittedAt,
            'confirmed_at' => Carbon::now()->toIso8601String(),
            'site' => $signup->site,
            'lists' => implode(',', $ids),
        ]);

        // Join each list, skipping one whose status blocks the address and noting one Sendy refuses it on
        $joined = [];
        $refused = [];
        try {
            foreach ($lists as $index => $handle) {
                if (in_array($sendy->status($signup->email, $ids[$index]), SendyClient::BLOCKED_STATUSES, true)) {
                    $refused[] = $handle;

                    continue;
                }

                try {
                    $sendy->subscribe($signup->email, $ids[$index], $signup->name, $fields, $signup->ip, $signup->source);
                    $joined[] = $handle;
                } catch (SendyException $sendyException) {
                    if (! $sendyException->permanent) {
                        throw $sendyException;
                    }

                    $refused[] = $handle;
                }
            }
        } catch (SendyException $sendyException) {
            // Joining again is safe, as a list the address is on answers that it already is
            Log::error('A confirmed signup could not be subscribed in Sendy.', ['site' => $signup->site, 'lists' => $lists, 'joined' => $joined, 'message' => $sendyException->getMessage()]);

            return $this->message($signup->site, 'We could not finish your signup', [
                ...($joined === [] ? [] : ['You are subscribed to '.implode(', ', $this->labels($joined)).'.']),
                'Something went wrong on our side. Use the link in your email again later.',
            ], 502);
        }

        // An address Sendy will not take is the address's own state, which no retry changes, so nothing is logged
        $manage = ['url' => $this->links->preferences($signup->email, $signup->site), 'label' => 'Manage your subscriptions'];
        $cannot = 'Your address cannot be subscribed to '.implode(', ', $this->labels($refused)).': mail to it has bounced, been marked as spam, or been suppressed. Contact us if you think this is a mistake.';
        if ($joined === []) {
            return $this->message($signup->site, 'Your address cannot be subscribed', [$cannot]);
        }

        return $this->message($signup->site, 'You are subscribed', [
            'Thank you for confirming. You will now receive '.implode(', ', $this->labels($joined)).'.',
            ...($refused === [] ? [] : [$cannot]),
        ], 200, $manage);
    }

    /**
     * The rate limiter's key for an address: an HMAC of it under the application key, so the limiter's cache holds no address.
     *
     * @param  string  $email  The address; its case is ignored, and nothing else is normalized.
     *
     * @throws RuntimeException When the application has no key, under which the HMAC could be recomputed by anyone.
     */
    public static function recipientKey(string $email): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('The signup limit needs the application key (`app.key`) set.');
        }

        return hash_hmac('sha256', mb_strtolower($email), $key);
    }

    /**
     * Show the page of a cancellation link: nothing was stored, so there is nothing to remove.
     */
    public function cancel(Request $request): Response
    {
        try {
            $data = $this->signed->open(SignedLinks::CANCEL, $request->query('token'));
        } catch (InvalidLink $invalidLink) {
            return $this->refused($invalidLink);
        }

        return $this->message(is_string($data['site'] ?? null) ? $data['site'] : null, 'You will not be subscribed', ['Nothing more will be sent to your address. We did not keep it.']);
    }

    /**
     * The labels of list handles, as the settings name them.
     *
     * @param  list<string>  $lists  The list handles.
     * @return list<string>
     */
    private function labels(array $lists): array
    {
        return array_map(fn (string $handle): string => $this->settings->lists[$handle]['label'] ?? $handle, $lists);
    }

    /**
     * The handle of a site the form named, or of the default site when it named none that exists.
     */
    private static function siteHandle(mixed $handle): string
    {
        $site = is_string($handle) ? Sites::get($handle) : null;
        $site = $site instanceof Site ? $site : Sites::default();

        $resolved = $site instanceof Site ? $site->handle() : null;

        return is_string($resolved) ? $resolved : 'default';
    }

    /**
     * The address of the page the form was on: the form's own `source` field, or the referrer, when it is a web address.
     */
    private static function sourceUrl(Request $request): string
    {
        $source = $request->input('source');
        $source = is_string($source) && $source !== '' ? $source : $request->headers->get('referer', '');

        return is_string($source) && strlen($source) <= 2000 && filter_var($source, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $source) === 1 ? $source : '';
    }
}
