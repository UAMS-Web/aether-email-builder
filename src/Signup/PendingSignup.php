<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Signup;

use InvalidArgumentException;

/**
 * A signup waiting for its address to be confirmed, with the consent record that goes to Sendy at confirmation.
 *
 * It exists only inside the confirmation link's sealed token; the add-on never stores it.
 */
final readonly class PendingSignup
{
    /**
     * The signup.
     *
     * @param  string  $email  The address to subscribe.
     * @param  string  $name  The name given, or an empty string.
     * @param  list<string>  $lists  The list handles to subscribe to.
     * @param  string  $site  The handle of the site the form was on.
     * @param  string  $source  The address of the page the form was on.
     * @param  string  $ip  The IP address the submission came from.
     * @param  string  $submittedAt  When it was submitted, as an ISO 8601 time.
     */
    public function __construct(
        public string $email,
        public string $name,
        public array $lists,
        public string $site,
        public string $source,
        public string $ip,
        public string $submittedAt,
    ) {}

    /**
     * Read a signup back from a token's data.
     *
     * @param  array<string, mixed>  $data  The data {@see toArray()} gave.
     *
     * @throws InvalidArgumentException When the data is not a signup.
     */
    public static function fromArray(array $data): self
    {
        $lists = $data['lists'] ?? null;
        foreach (['email', 'name', 'site', 'source', 'ip', 'submitted_at'] as $key) {
            if (! is_string($data[$key] ?? null)) {
                throw new InvalidArgumentException("A pending signup needs its '{$key}'.");
            }
        }

        if (! is_array($lists) || $lists === [] || ! array_is_list($lists) || array_filter($lists, is_string(...)) !== $lists) {
            throw new InvalidArgumentException('A pending signup needs its list handles.');
        }

        /** @var array{email: string, name: string, site: string, source: string, ip: string, submitted_at: string} $data */
        return new self($data['email'], $data['name'], $lists, $data['site'], $data['source'], $data['ip'], $data['submitted_at']);
    }

    /**
     * The signup as a token's data.
     *
     * @return array{email: string, name: string, lists: list<string>, site: string, source: string, ip: string, submitted_at: string}
     */
    public function toArray(): array
    {
        return [
            'email' => $this->email,
            'name' => $this->name,
            'lists' => $this->lists,
            'site' => $this->site,
            'source' => $this->source,
            'ip' => $this->ip,
            'submitted_at' => $this->submittedAt,
        ];
    }
}
