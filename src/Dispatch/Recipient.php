<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dispatch;

use InvalidArgumentException;

/**
 * One person a one-off send goes to: an address, and a name when one was given.
 */
final readonly class Recipient
{
    /**
     * The recipient.
     *
     * @param  string  $email  The address.
     * @param  string  $name  The name, or nothing.
     *
     * @throws InvalidArgumentException When the address is not an email address, or the name holds a line break.
     */
    public function __construct(
        public string $email,
        public string $name = '',
    ) {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("'{$email}' is not an email address.");
        }

        if (preg_match('/[\r\n]/', $name) === 1) {
            throw new InvalidArgumentException("The name given for {$email} runs over more than one line.");
        }
    }

    /**
     * The first word of the name, for the `first_name` merge tag, or nothing.
     *
     * A name written `Last, First` gives the first word after the comma.
     */
    public function firstName(): string
    {
        $given = str_contains($this->name, ',') ? substr($this->name, strpos($this->name, ',') + 1) : $this->name;
        $words = preg_split('/\s+/', trim($given), 2);

        return is_array($words) ? $words[0] : '';
    }

    /**
     * Read a pasted list of recipients: one per line or separated by commas or semicolons, each an
     * address or `Name <address>`, where the name may be `Last, First` as an address book copies it. Repeats of an address are dropped, case ignored, keeping the first.
     *
     * @param  string  $pasted  The pasted text.
     * @return list<self>
     *
     * @throws InvalidArgumentException Naming each entry that is not an address.
     */
    public static function parse(string $pasted): array
    {
        $recipients = [];
        $wrong = [];
        foreach (self::entries($pasted) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }

            $name = '';
            $email = $entry;
            if (preg_match('/\A(.*?)\s*<([^<>]+)>\z/', $entry, $match) === 1) {
                $name = trim($match[1], " \t\"'");
                $email = trim($match[2]);
            }

            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $wrong[] = $entry;

                continue;
            }

            $recipients[strtolower($email)] ??= new self($email, $name);
        }

        if ($wrong !== []) {
            throw new InvalidArgumentException('These are not email addresses: '.implode('; ', $wrong).'.');
        }

        return array_values($recipients);
    }

    /**
     * The fingerprint of a set of recipients: their addresses, case ignored, and names, in order.
     *
     * It stands in for the addresses once they are purged, and lets an approval cover them.
     *
     * @param  list<self>  $recipients  The recipients.
     */
    public static function hash(array $recipients): string
    {
        return hash('sha256', json_encode(array_map(static fn (self $recipient): array => [strtolower($recipient->email), $recipient->name], $recipients), JSON_THROW_ON_ERROR));
    }

    /**
     * Split a paste into entries.
     *
     * A line break always separates entries, so an unclosed quote cannot swallow the rest of the paste.
     * A semicolon separates them outside quotes and angle brackets, and so does a comma, but only once
     * the entry so far holds an address, so `Doe, Pat <pat@example.org>`
     * stays one entry while `pat@example.org, lee@example.org` is two.
     *
     * @param  string  $pasted  The pasted text.
     * @return list<string>
     */
    private static function entries(string $pasted): array
    {
        $entries = [];
        $current = '';
        $quoted = false;
        $bracketed = false;
        foreach (mb_str_split($pasted) as $character) {
            // Track quotes and angle brackets, inside which nothing separates
            if ($character === '"' && ! $bracketed) {
                $quoted = ! $quoted;
            } elseif ($character === '<' && ! $quoted) {
                $bracketed = true;
            } elseif ($character === '>' && ! $quoted) {
                $bracketed = false;
            }

            $separates = in_array($character, ["\r", "\n"], true)
                || (! $quoted && ! $bracketed && ($character === ';' || ($character === ',' && str_contains($current, '@'))));
            if ($separates) {
                $entries[] = $current;
                $current = '';
                $quoted = false;
                $bracketed = false;

                continue;
            }

            $current .= $character;
        }

        $entries[] = $current;

        return $entries;
    }
}
