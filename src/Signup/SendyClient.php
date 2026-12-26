<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Signup;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;

/**
 * Subscribes and unsubscribes an address through Sendy's API, and reads its status on a list.
 *
 * Sendy holds the subscriber; this client passes an address through and keeps nothing. An
 * error it raises names the list and Sendy's answer, never the address.
 *
 * @see https://sendy.co/api
 */
final readonly class SendyClient
{
    /**
     * The statuses after which a list cannot be rejoined from a form or the preference center.
     *
     * @var list<string>
     */
    public const array BLOCKED_STATUSES = ['Bounced', 'Soft bounced', 'Complained'];

    /**
     * Sendy's answers to a subscription that refuse the address itself, which no retry changes.
     *
     * @var list<string>
     */
    public const array REFUSED_ANSWERS = ['Bounced email address.', 'Email is suppressed.', 'Invalid email address.'];

    /**
     * The client.
     *
     * @param  Factory  $http  The HTTP client factory.
     * @param  string  $url  The Sendy installation's base address, without a trailing slash.
     * @param  string  $apiKey  The Sendy API key.
     */
    public function __construct(
        private Factory $http,
        private string $url,
        private string $apiKey,
    ) {}

    /**
     * Subscribe an address to a list as single opt-in, its consent already confirmed.
     *
     * An address already on the list is left as it is.
     *
     * @param  string  $email  The address.
     * @param  string  $listId  The Sendy list ID.
     * @param  string  $name  The subscriber's name, or an empty string.
     * @param  array<string, string>  $fields  Custom field values, by the field's personalization tag.
     * @param  string|null  $ip  The address the signup came from.
     * @param  string|null  $referrer  The page the signup came from.
     *
     * @throws SendyException When Sendy cannot be reached or refuses the subscription; `permanent` when it refuses the address itself.
     */
    public function subscribe(string $email, string $listId, string $name = '', array $fields = [], ?string $ip = null, ?string $referrer = null): void
    {
        $answer = $this->post('/subscribe', [
            ...$fields,
            'api_key' => $this->apiKey,
            'email' => $email,
            'list' => $listId,
            'name' => $name,
            'ipaddress' => $ip ?? '',
            'referrer' => $referrer ?? '',
            'silent' => 'true',
            'boolean' => 'true',
        ], $listId);

        if (! self::succeeded($answer) && $answer !== 'Already subscribed.') {
            throw new SendyException("Sendy refused a subscription to the list '{$listId}': {$answer}", in_array($answer, self::REFUSED_ANSWERS, true));
        }
    }

    /**
     * Unsubscribe an address from a list. An address not on the list is left as it is.
     *
     * @param  string  $email  The address.
     * @param  string  $listId  The Sendy list ID.
     *
     * @throws SendyException When Sendy cannot be reached or refuses the request.
     */
    public function unsubscribe(string $email, string $listId): void
    {
        $answer = $this->post('/unsubscribe', ['email' => $email, 'list' => $listId, 'boolean' => 'true'], $listId);

        if (! self::succeeded($answer) && $answer !== 'Email does not exist.') {
            throw new SendyException("Sendy refused an unsubscribe from the list '{$listId}': {$answer}");
        }
    }

    /**
     * Read an address's status on a list: one of Sendy's statuses, or `Not subscribed` when it is not on the list.
     *
     * @param  string  $email  The address.
     * @param  string  $listId  The Sendy list ID.
     *
     * @throws SendyException When Sendy cannot be reached or answers with an error.
     */
    public function status(string $email, string $listId): string
    {
        $answer = $this->post('/api/subscribers/subscription-status.php', ['api_key' => $this->apiKey, 'email' => $email, 'list_id' => $listId], $listId);

        return self::readStatus($answer, $listId);
    }

    /**
     * Read many statuses at once, a few requests at a time, as `status()` reads one.
     *
     * @param  array<array-key, array{email: string, list: string}>  $queries  Each address and Sendy list ID, by a key of the caller's.
     * @param  int<1, max>  $concurrency  How many requests run at once.
     * @return array<array-key, string> Each status, by the query's key.
     *
     * @throws SendyException When Sendy cannot be reached or answers with an error for any of them, naming the list and not the address.
     */
    public function statuses(array $queries, int $concurrency = 10): array
    {
        $responses = $this->http->pool(function (Pool $pool) use ($queries): void {
            foreach ($queries as $key => $query) {
                $pool->as((string) $key)->asForm()->timeout(15)->post($this->url.'/api/subscribers/subscription-status.php', ['api_key' => $this->apiKey, 'email' => $query['email'], 'list_id' => $query['list']]);
            }
        }, $concurrency);

        $statuses = [];
        foreach ($queries as $key => $query) {
            $response = $responses[(string) $key] ?? null;
            if (! $response instanceof Response) {
                throw new SendyException("Sendy could not be reached for the list '{$query['list']}'.");
            }

            if (! $response->successful()) {
                throw new SendyException("Sendy answered HTTP {$response->status()} for the list '{$query['list']}'.");
            }

            $statuses[$key] = self::readStatus(trim($response->body()), $query['list']);
        }

        return $statuses;
    }

    /**
     * One of Sendy's statuses from its answer.
     *
     * @param  string  $answer  Sendy's answer.
     * @param  string  $listId  The Sendy list ID.
     *
     * @throws SendyException When the answer is not a status.
     */
    private static function readStatus(string $answer, string $listId): string
    {
        return match ($answer) {
            'Subscribed', 'Unsubscribed', 'Unconfirmed', 'Bounced', 'Soft bounced', 'Complained' => $answer,
            'Email does not exist in list' => 'Not subscribed',
            default => throw new SendyException("Sendy could not read a status on the list '{$listId}': {$answer}"),
        };
    }

    /**
     * Post a form to Sendy and return its plain-text answer.
     *
     * @param  string  $path  The endpoint, from the installation's base address.
     * @param  array<string, string>  $form  The form fields.
     * @param  string  $listId  The list, for an error message.
     *
     * @throws SendyException When Sendy cannot be reached or answers with an HTTP error.
     */
    private function post(string $path, array $form, string $listId): string
    {
        try {
            $response = $this->http->asForm()->timeout(15)->post($this->url.$path, $form);
        } catch (ConnectionException $connectionException) {
            throw new SendyException("Sendy could not be reached for the list '{$listId}'.", previous: $connectionException);
        }

        if (! $response->successful()) {
            throw new SendyException("Sendy answered HTTP {$response->status()} for the list '{$listId}'.");
        }

        return trim($response->body());
    }

    /**
     * Whether a plain-text answer is Sendy's success.
     */
    private static function succeeded(string $answer): bool
    {
        return $answer === '1' || $answer === 'true';
    }
}
