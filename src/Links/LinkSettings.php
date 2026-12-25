<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Links;

use InvalidArgumentException;

/**
 * What the link pass needs: the site a relative link belongs to, and the campaign's UTM values.
 */
final readonly class LinkSettings
{
    /**
     * The UTM parameters a campaign sets, in the order they are added to a link.
     */
    public const array UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign'];

    /**
     * The UTM defaults when the `aether-email-builder.links` config sets none.
     */
    private const array DEFAULTS = ['utm_source' => 'newsletter', 'utm_medium' => 'email'];

    /**
     * Hold the site's address and the UTM values, each checked.
     *
     * @param  string|null  $base  The site's absolute address, which a relative link is resolved against; null to leave relative links as they are.
     * @param  array<string, string>  $utm  The UTM parameters added to every tracked web link, keyed by name; empty to add none.
     * @param  list<string>  $placeholders  The sending service's placeholders, such as `[unsubscribe]`, which a link may be and which are left as written.
     *
     * @throws InvalidArgumentException When the address is not absolute, or a UTM value is unknown or blank.
     */
    public function __construct(
        public ?string $base = null,
        public array $utm = [],
        public array $placeholders = ['[unsubscribe]', '[webversion]'],
    ) {
        if ($base !== null && preg_match('#\Ahttps?://[^/\s?\#]+#i', $base) !== 1) {
            throw new InvalidArgumentException("The site address '{$base}' is not an absolute http or https address.");
        }

        foreach ($utm as $key => $value) {
            if (! in_array($key, self::UTM_KEYS, true)) {
                throw new InvalidArgumentException("The link setting '{$key}' is not a UTM parameter.");
            }

            if (trim($value) === '') {
                throw new InvalidArgumentException("The UTM parameter '{$key}' is blank.");
            }
        }
    }

    /**
     * The UTM source and medium a campaign uses when it sets none, from the `aether-email-builder.links` config.
     *
     * @param  mixed  $config  The config value; null for the defaults.
     * @return array{utm_source: string, utm_medium: string}
     *
     * @throws InvalidArgumentException When the config is not shaped as documented.
     */
    public static function defaults(mixed $config): array
    {
        if ($config === null) {
            return self::DEFAULTS;
        }

        if (! is_array($config)) {
            throw new InvalidArgumentException('The `aether-email-builder.links` config is not an array.');
        }

        // Each key is a default, and each value is a word
        $defaults = self::DEFAULTS;
        foreach ($config as $key => $value) {
            if (! array_key_exists($key, self::DEFAULTS)) {
                throw new InvalidArgumentException("The `aether-email-builder.links` config has the unknown key '{$key}'.");
            }

            if (! is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException("The `aether-email-builder.links.{$key}` config is not text.");
            }

            $defaults[$key] = trim($value);
        }

        return $defaults;
    }
}
