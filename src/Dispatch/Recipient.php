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
     * The credentials and suffixes a name may carry after a comma, without their periods.
     *
     * The match is exact, case included, so a given name such as `Ma` is not taken for one.
     */
    private const array CREDENTIALS = [
        'Jr', 'Sr', 'II', 'III', 'IV',
        'MD', 'DO', 'MBBS', 'PhD', 'DrPH', 'PharmD', 'DNP', 'DPT', 'DDS', 'DMD', 'DVM', 'DPM', 'OD', 'EdD', 'PsyD', 'ScD', 'AuD', 'JD',
        'RN', 'BSN', 'MSN', 'APRN', 'APN', 'CRNA', 'CNM', 'CNP', 'FNP', 'NP', 'LPN', 'PA', 'PA-C', 'RPh', 'RD', 'LD', 'PT', 'OT', 'LCSW', 'LMSW', 'LPC',
        'MPH', 'MHA', 'MBA', 'MPA', 'MHSA', 'MS', 'MA', 'MSc', 'MEd', 'MSW', 'BS', 'BA', 'CPA', 'Esq',
        'FACP', 'FACS', 'FAAP', 'FACC', 'FACOG', 'FAAFP', 'FAAN', 'FACHE',
    ];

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
     * A name written `Last, First` gives the first word after the comma. Credentials and suffixes
     * after a comma, as in `Pat Doe, MD` or `Doe, Pat, MD`, are no part of it, and a family name
     * with only those, such as `Doe, MD`, gives nothing, so the tag's fallback is used.
     */
    public function firstName(): string
    {
        // Leave out the parts that are only credentials or a suffix
        $parts = array_values(array_filter(array_map(trim(...), explode(',', $this->name)), static fn (string $part): bool => $part !== ''));
        $names = array_values(array_filter($parts, static fn (string $part): bool => ! self::isCredentials($part)));

        // Take `First Last`, or the part after the family name in `Last, First`
        $given = $names[1] ?? $names[0] ?? '';
        $words = preg_split('/\s+/', $given) ?: [''];

        return count($names) === 1 && count($parts) > 1 && count($words) === 1 ? '' : $words[0];
    }

    /**
     * Whether a part of a name holds only credentials or a suffix, such as `MD`, `Ph.D.` or `Jr.`.
     *
     * @param  string  $part  The part, between commas.
     */
    private static function isCredentials(string $part): bool
    {
        $words = preg_split('/[\s\/]+/', str_replace('.', '', $part)) ?: [];

        return array_diff($words, self::CREDENTIALS) === [];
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
