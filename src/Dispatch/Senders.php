<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use InvalidArgumentException;

/**
 * The approved senders a campaign may be sent from, by handle, from the `sending.senders` config.
 */
final readonly class Senders
{
    /**
     * The senders.
     *
     * @param  array<string, Sender>  $senders  The senders, by handle.
     */
    public function __construct(private array $senders = []) {}

    /**
     * The senders the config lists.
     *
     * @param  mixed  $config  The `sending.senders` config value.
     *
     * @throws InvalidArgumentException When the value is not senders by handle, or a sender lacks a part or has a malformed one.
     */
    public static function fromConfig(mixed $config): self
    {
        if ($config === null) {
            return new self;
        }

        if (! is_array($config)) {
            throw new InvalidArgumentException('The `aether-email-builder.sending.senders` config lists senders by handle.');
        }

        $senders = [];
        foreach ($config as $handle => $sender) {
            if (! is_string($handle) || ! is_array($sender) || ! is_string($sender['name'] ?? null) || ! is_string($sender['email'] ?? null)) {
                throw new InvalidArgumentException("The sender '{$handle}' in `aether-email-builder.sending.senders` needs a `name` and an `email`.");
            }

            $replyTo = $sender['reply_to'] ?? $sender['email'];
            $senders[$handle] = new Sender($sender['name'], $sender['email'], is_string($replyTo) ? $replyTo : $sender['email']);
        }

        return new self($senders);
    }

    /**
     * The sender of a handle, or null when it is not approved.
     *
     * @param  string  $handle  The handle.
     */
    public function find(string $handle): ?Sender
    {
        return $this->senders[$handle] ?? null;
    }

    /**
     * The senders as a select field offers them: each handle's label naming the sender and address.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        return array_map(static fn (Sender $sender): string => "{$sender->name} <{$sender->email}>", $this->senders);
    }
}
