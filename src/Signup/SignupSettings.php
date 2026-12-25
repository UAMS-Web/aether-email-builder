<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Signup;

use InvalidArgumentException;

/**
 * The signup settings, read from the `aether-email-builder.signup` config.
 *
 * Every value is checked as it is read, so a malformed setting fails with a message naming it
 * rather than as a wrong request to Sendy.
 */
final readonly class SignupSettings
{
    /**
     * The settings.
     *
     * @param  string|null  $sendyUrl  The Sendy installation's base address, without a trailing slash.
     * @param  string|null  $apiKey  The Sendy API key.
     * @param  array<string, array{id: string, label: string}>  $lists  The lists a form may subscribe to, by handle.
     * @param  string  $template  The handle of the template the confirmation email is compiled with.
     * @param  int  $confirmHours  How long a confirmation link works, in hours.
     * @param  int  $linkDays  How long a preference-center or unsubscribe link works, in days.
     * @param  string  $honeypot  The name of the form's honeypot field.
     * @param  int  $perMinute  The most submissions one IP address may make in a minute.
     * @param  int  $perRecipient  The most confirmation emails one address may be sent in an hour, whatever the IP address.
     * @param  array<string, string>  $consentFields  The Sendy custom field each consent part is written to.
     */
    public function __construct(
        public ?string $sendyUrl,
        public ?string $apiKey,
        public array $lists,
        public string $template = 'newsletter',
        public int $confirmHours = 48,
        public int $linkDays = 365,
        public string $honeypot = 'aeb_website',
        public int $perMinute = 5,
        public array $consentFields = [],
        public int $perRecipient = 3,
    ) {}

    /**
     * Read the settings from the config value.
     *
     * @param  mixed  $config  The `aether-email-builder.signup` config value.
     *
     * @throws InvalidArgumentException When a setting is not shaped as the config file describes.
     */
    public static function fromConfig(mixed $config): self
    {
        $config = is_array($config) ? $config : [];
        $url = self::optionalText($config, 'sendy_url');

        return new self(
            $url === null ? null : rtrim($url, '/'),
            self::optionalText($config, 'sendy_api_key'),
            self::lists($config['lists'] ?? []),
            self::text($config, 'template', 'newsletter'),
            self::positive($config, 'confirm_hours', 48),
            self::positive($config, 'link_days', 365),
            self::text($config, 'honeypot', 'aeb_website'),
            self::positive($config, 'per_minute', 5),
            self::consentFields($config['consent_fields'] ?? []),
            self::positive($config, 'per_recipient', 3),
        );
    }

    /**
     * Whether Sendy's address and API key are both set, without which no signup is taken.
     */
    public function isConfigured(): bool
    {
        return $this->sendyUrl !== null && $this->apiKey !== null;
    }

    /**
     * Whether a list handle is one a form may subscribe to.
     */
    public function hasList(string $handle): bool
    {
        return array_key_exists($handle, $this->lists);
    }

    /**
     * A consent record's parts under the Sendy custom field names configured for them; a part with no field is left out.
     *
     * @param  array<string, string>  $parts  The consent parts: `submitted_at`, `confirmed_at`, `site` and `lists`.
     * @return array<string, string>
     */
    public function consentRecord(array $parts): array
    {
        $fields = [];
        foreach ($this->consentFields as $part => $name) {
            if (array_key_exists($part, $parts)) {
                $fields[$name] = $parts[$part];
            }
        }

        return $fields;
    }

    /**
     * Read an optional text setting, null when it is unset or blank.
     *
     * @param  array<array-key, mixed>  $config  The signup config.
     *
     * @throws InvalidArgumentException When the setting is set and is not text.
     */
    private static function optionalText(array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("The `aether-email-builder.signup.{$key}` config must be text.");
        }

        return trim($value) === '' ? null : trim($value);
    }

    /**
     * Read a text setting that has a default.
     *
     * @param  array<array-key, mixed>  $config  The signup config.
     *
     * @throws InvalidArgumentException When the setting is set and is not text.
     */
    private static function text(array $config, string $key, string $default): string
    {
        return self::optionalText($config, $key) ?? $default;
    }

    /**
     * Read a positive whole number setting that has a default.
     *
     * @param  array<array-key, mixed>  $config  The signup config.
     *
     * @throws InvalidArgumentException When the setting is set and is not a positive whole number.
     */
    private static function positive(array $config, string $key, int $default): int
    {
        $value = $config[$key] ?? $default;
        if (! is_int($value) || $value < 1) {
            throw new InvalidArgumentException("The `aether-email-builder.signup.{$key}` config must be a positive whole number.");
        }

        return $value;
    }

    /**
     * Read the list allow-list.
     *
     * @return array<string, array{id: string, label: string}>
     *
     * @throws InvalidArgumentException When the value or an entry is not shaped as the config file describes.
     */
    private static function lists(mixed $lists): array
    {
        if (! is_array($lists)) {
            throw new InvalidArgumentException('The `aether-email-builder.signup.lists` config is a list of Sendy lists by handle.');
        }

        $read = [];
        foreach ($lists as $handle => $list) {
            if (! is_string($handle) || ! is_array($list) || ! is_string($list['id'] ?? null) || trim($list['id']) === '') {
                throw new InvalidArgumentException("The signup list '{$handle}' in `aether-email-builder.signup.lists` needs the Sendy list `id`.");
            }

            $label = $list['label'] ?? null;
            $read[$handle] = ['id' => trim($list['id']), 'label' => is_string($label) && trim($label) !== '' ? trim($label) : $handle];
        }

        return $read;
    }

    /**
     * Read the consent field names, leaving out a part set to null.
     *
     * @return array<string, string>
     *
     * @throws InvalidArgumentException When the value or a name is not text.
     */
    private static function consentFields(mixed $fields): array
    {
        if (! is_array($fields)) {
            throw new InvalidArgumentException('The `aether-email-builder.signup.consent_fields` config is a list of Sendy custom field names by consent part.');
        }

        $read = [];
        foreach ($fields as $part => $name) {
            if ($name === null) {
                continue;
            }

            if (! is_string($part) || ! is_string($name) || trim($name) === '') {
                throw new InvalidArgumentException("The consent part '{$part}' in `aether-email-builder.signup.consent_fields` needs a Sendy custom field name, or null.");
            }

            $read[$part] = trim($name);
        }

        return $read;
    }
}
