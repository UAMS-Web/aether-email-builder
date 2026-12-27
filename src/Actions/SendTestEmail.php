<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Actions;

use Illuminate\Support\Collection as Items;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use RuntimeException;
use Statamic\Actions\Action;
use Statamic\Auth\User;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\User as Users;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Mail\TestCampaignMail;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * The entry action that mails a campaign, as saved, to a few addresses as a test.
 *
 * It sends through the host's configured mailer to the addresses typed into its
 * form, never to a list, one message to each address so no recipient sees another's. It writes nothing: the campaign is not saved, and no send
 * is recorded. It needs its own permission, and each user's test sends are limited
 * per hour.
 */
final class SendTestEmail extends Action
{
    /**
     * The permission a user needs to send a test.
     */
    public const string PERMISSION = 'send campaign test emails';

    /**
     * The most addresses one test may go to, unless the config says otherwise.
     */
    public const int DEFAULT_MAX_RECIPIENTS = 5;

    /**
     * The most tests one user may send in an hour, unless the config says otherwise.
     */
    public const int DEFAULT_PER_HOUR = 10;

    /**
     * The icon beside the action's name.
     *
     * @var string
     */
    protected $icon = 'mail';

    /**
     * The action's name in the Control Panel.
     */
    #[\Override]
    public static function title(): string
    {
        return __('Send test email');
    }

    /**
     * Offer the action on an entry of the campaign collection.
     *
     * @param  mixed  $item  The item the action may be offered on.
     */
    #[\Override]
    public function visibleTo($item): bool
    {
        $collection = $item instanceof Entry ? $item->collection() : null;

        return $collection instanceof Collection && $collection->handle() === ServiceProvider::campaignCollection();
    }

    /**
     * Offer it on one campaign at a time only.
     *
     * @param  mixed  $items  The items selected together.
     */
    #[\Override]
    public function visibleToBulk($items): bool
    {
        return false;
    }

    /**
     * Allow a user who may view the campaign and holds the test-send permission, as a super user does.
     *
     * The entry must be a campaign: the run endpoint checks this, not the menu's visibleTo().
     * A super user's own permission list holds only `super`, so it is checked apart.
     *
     * @param  mixed  $user  The user.
     * @param  mixed  $item  The campaign entry.
     */
    #[\Override]
    public function authorize($user, $item): bool
    {
        return $user instanceof User && $this->visibleTo($item) && $user->can('view', $item) && ($user->isSuper() || $user->hasPermission(self::PERMISSION));
    }

    /**
     * The button that sends the test.
     */
    #[\Override]
    public function buttonText(): string
    {
        return __('Send test');
    }

    /**
     * The form's one field: the addresses, filled with the signed-in user's own.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\Override]
    protected function fieldItems(): array
    {
        $user = Users::current();
        $email = $user instanceof User ? $user->email() : null;

        return [
            'recipients' => [
                'type' => 'textarea',
                'display' => __('Send to'),
                'instructions' => __('Up to :count email addresses, separated by commas or new lines.', ['count' => self::maxRecipients()]),
                'default' => is_string($email) ? $email : '',
                'validate' => ['required'],
            ],
        ];
    }

    /**
     * Mail the campaign to the addresses as a test.
     *
     * @param  Items<int, Entry>  $items  The one campaign entry.
     * @param  array<string, mixed>  $values  The form's values: `recipients`.
     * @return string The message the Control Panel shows.
     *
     * @throws InvalidArgumentException When the addresses are missing, malformed or too many.
     * @throws RuntimeException When the user has sent too many tests this hour, the campaign does not compile, or the mailer fails.
     */
    #[\Override]
    public function run($items, $values): string
    {
        $entry = $items->first();
        if (! $entry instanceof Entry) {
            throw new RuntimeException(__('There is no campaign to send.'));
        }

        $recipients = self::recipients($values['recipients'] ?? null);

        // Refuse once the user has used up this hour's tests, before compiling or sending anything
        $user = Users::current();
        $id = $user instanceof User ? $user->getAuthIdentifier() : null;
        $key = 'aether-email-builder:test-send:'.(is_scalar($id) ? (string) $id : 'guest');
        if (RateLimiter::tooManyAttempts($key, self::perHour())) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            throw new RuntimeException(__('You have sent :count test emails this hour. Try again in :minutes minutes.', ['count' => self::perHour(), 'minutes' => max(1, $minutes)]));
        }

        // Compile the campaign as saved, with each merge tag's sample value; one that does not
        // compile says why on its preview page
        try {
            $compiled = app(MergeTagRegistry::class)->fillSamples(app(CampaignCompiler::class)->compile($entry));
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new RuntimeException(__('The campaign does not compile, so no test was sent: :reason', ['reason' => $invalidArgumentException->getMessage()]), previous: $invalidArgumentException);
        }

        // Send one message to each address, and count the test once any of them has gone. A mailer
        // failure is logged in full and reported plainly, as its own text can name the mail host
        $mail = new TestCampaignMail($compiled, ServiceProvider::unsubscribePlaceholder());
        $sent = 0;
        try {
            foreach ($recipients as $recipient) {
                Mail::to($recipient)->send(clone $mail);
                $sent++;
            }
        } catch (TransportExceptionInterface $transportException) {
            Log::error('A campaign test email could not be sent.', ['entry' => $entry->id(), 'exception' => $transportException]);

            if ($sent > 0) {
                RateLimiter::hit($key, 3600);

                throw new RuntimeException(__(
                    "The test went to the first :count of :total addresses, and then the site's mailer failed on :address. The addresses after it were not tried. The error is in the site's log.",
                    ['count' => $sent, 'total' => count($recipients), 'address' => $recipients[$sent]],
                ), previous: $transportException);
            }

            throw new RuntimeException(__("The test could not be sent through the site's mailer. The error is in the site's log."), previous: $transportException);
        }

        RateLimiter::hit($key, 3600);

        return trans_choice('Test email sent to :count address.|Test email sent to :count addresses.', count($recipients), ['count' => count($recipients)]);
    }

    /**
     * The addresses typed into the form, each checked, with repeats removed.
     *
     * @param  mixed  $value  The field's value.
     * @return non-empty-list<string>
     *
     * @throws InvalidArgumentException When there is none, one is not an email address, or there are too many.
     */
    public static function recipients(mixed $value): array
    {
        $parts = is_string($value) ? preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) : [];

        // Drop repeats compared without case, keeping each address as first typed
        $addresses = [];
        foreach ($parts === false ? [] : $parts as $part) {
            $addresses[strtolower($part)] ??= $part;
        }

        $addresses = array_values($addresses);
        if ($addresses === []) {
            throw new InvalidArgumentException(__('Enter at least one email address.'));
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException(__(':address is not an email address.', ['address' => $address]));
            }
        }

        if (count($addresses) > self::maxRecipients()) {
            throw new InvalidArgumentException(__('A test goes to at most :count addresses.', ['count' => self::maxRecipients()]));
        }

        return $addresses;
    }

    /**
     * The most addresses one test may go to, from the `test_send.max_recipients` config.
     */
    public static function maxRecipients(): int
    {
        return self::positive('max_recipients', self::DEFAULT_MAX_RECIPIENTS);
    }

    /**
     * The most tests one user may send in an hour, from the `test_send.per_hour` config.
     */
    public static function perHour(): int
    {
        return self::positive('per_hour', self::DEFAULT_PER_HOUR);
    }

    /**
     * A `test_send` config value that must be a positive whole number.
     *
     * @param  string  $key  The key under `test_send`.
     * @param  int  $default  The value when the key is not set.
     *
     * @throws InvalidArgumentException When it is set to anything but a positive whole number.
     */
    private static function positive(string $key, int $default): int
    {
        $value = config("aether-email-builder.test_send.{$key}", $default);
        if (! is_int($value) || $value < 1) {
            throw new InvalidArgumentException("The `aether-email-builder.test_send.{$key}` config must be a positive whole number.");
        }

        return $value;
    }
}
