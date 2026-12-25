<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Signup;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use JsonException;

/**
 * Seals the data a public signup link carries, and opens it again.
 *
 * A token is the data, the link's purpose and its expiry, encrypted with the application key
 * and signed with an HMAC-SHA256 over the ciphertext, which is Laravel's encrypter. A changed
 * token fails the HMAC, a token for one purpose is refused for another, and an expired one is
 * refused by its expiry. Nothing is stored: the token is the only copy of what it carries.
 */
final readonly class SignedLinks
{
    /**
     * The purposes a token is sealed for.
     */
    public const string CONFIRM = 'confirm';

    public const string CANCEL = 'cancel';

    public const string PREFERENCES = 'preferences';

    public const string UNSUBSCRIBE = 'unsubscribe';

    /**
     * The links.
     *
     * @param  Encrypter  $encrypter  The application's encrypter.
     */
    public function __construct(private Encrypter $encrypter) {}

    /**
     * Seal data for one purpose, to expire after a number of seconds.
     *
     * @param  string  $purpose  The purpose the token may be opened for.
     * @param  array<string, mixed>  $data  The data, which must encode as JSON.
     * @param  int  $seconds  How long the token works.
     *
     * @throws JsonException When the data cannot be encoded.
     */
    public function seal(string $purpose, array $data, int $seconds): string
    {
        $payload = json_encode(['p' => $purpose, 'x' => Carbon::now()->getTimestamp() + $seconds, 'd' => $data], JSON_THROW_ON_ERROR);

        return $this->encrypter->encryptString($payload);
    }

    /**
     * Open a token sealed for a purpose, and return its data.
     *
     * @param  string  $purpose  The purpose the token must have been sealed for.
     * @param  mixed  $token  The token, as the request carried it.
     * @return array<string, mixed>
     *
     * @throws InvalidLink When the token is missing, changed, for another purpose, or expired.
     */
    public function open(string $purpose, mixed $token): array
    {
        if (! is_string($token) || $token === '') {
            throw InvalidLink::tampered();
        }

        // A token that fails the HMAC or does not decrypt is refused as changed
        try {
            $payload = json_decode($this->encrypter->decryptString($token), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw InvalidLink::tampered();
        }

        if (! is_array($payload) || ($payload['p'] ?? null) !== $purpose || ! is_int($payload['x'] ?? null) || ! is_array($payload['d'] ?? null)) {
            throw InvalidLink::tampered();
        }

        if ($payload['x'] < Carbon::now()->getTimestamp()) {
            throw InvalidLink::expired();
        }

        /** @var array<string, mixed> $data */
        $data = $payload['d'];

        return $data;
    }
}
