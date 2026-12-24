<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Brand;

use InvalidArgumentException;
use Statamic\Sites\Site;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;

/**
 * Reads brand values from the `aether-email-builder.brand` config.
 *
 * The config's `default` values apply to every site, and a site's entry under
 * `sites`, keyed by its handle, overrides them. The site's name always comes
 * from the site. Notices are listed by preflight profile, so a template's
 * profile decides which notices its campaigns carry.
 */
final class ConfigBrandResolver implements BrandResolver
{
    /**
     * The values each site may set.
     *
     * @var list<string>
     */
    private const array KEYS = ['logo_url', 'logo_alt', 'parent_name', 'parent_logo_url', 'postal_address', 'notices'];

    /**
     * Hold the brand config.
     *
     * @param  mixed  $config  The `aether-email-builder.brand` config value.
     */
    public function __construct(private readonly mixed $config) {}

    /**
     * The brand values a campaign from a site, on a template, carries.
     *
     * @param  Site  $site  The sending site.
     * @param  EmailTemplate  $template  The campaign's template.
     *
     * @throws InvalidArgumentException When the config is not shaped as the add-on documents.
     */
    #[\Override]
    public function resolve(Site $site, EmailTemplate $template): BrandValues
    {
        // Lay the site's values over the defaults
        $handle = self::optional($site->handle(), 'site handle') ?? '';
        $name = self::optional($site->name(), 'site name') ?? $handle;
        $config = self::section($this->config ?? [], 'brand');
        $sites = self::section($config['sites'] ?? [], 'brand.sites');
        $values = [
            ...self::section($config['default'] ?? [], 'brand.default'),
            ...self::section($sites[$handle] ?? [], "brand.sites.{$handle}"),
        ];
        foreach (array_keys($values) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                throw new InvalidArgumentException("The `aether-email-builder.brand` config names an unknown value '{$key}'.");
            }
        }

        // Pick the notices of the template's profile
        $notices = self::section($values['notices'] ?? [], 'brand notices');

        return new BrandValues(
            siteName: $name,
            logoUrl: self::optional($values['logo_url'] ?? null, 'logo_url'),
            logoAlt: self::optional($values['logo_alt'] ?? null, 'logo_alt') ?? $name,
            parentName: self::optional($values['parent_name'] ?? null, 'parent_name'),
            parentLogoUrl: self::optional($values['parent_logo_url'] ?? null, 'parent_logo_url'),
            postalAddress: self::lines($values['postal_address'] ?? null, 'postal_address'),
            postalAddressSource: "the `aether-email-builder.brand` config for the site '{$handle}'",
            notices: self::lines($notices[$template->profile] ?? null, "notices.{$template->profile}"),
        );
    }

    /**
     * A config section as an array keyed by name.
     *
     * @param  mixed  $value  The section.
     * @param  string  $name  The section's name, for the error.
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException When the section is not an array.
     */
    private static function section(mixed $value, string $name): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("The `aether-email-builder.{$name}` config must be a list of values by name.");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * An optional text value, or null when it is absent or blank.
     *
     * @param  mixed  $value  The value.
     * @param  string  $key  The value's name, for the error.
     *
     * @throws InvalidArgumentException When the value is not text.
     */
    private static function optional(mixed $value, string $key): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException("The brand value '{$key}' must be text.");
        }

        return $value === null || trim($value) === '' ? null : trim($value);
    }

    /**
     * A value of lines, given as text with line breaks or as a list, with blank lines dropped.
     *
     * @param  mixed  $value  The value.
     * @param  string  $key  The value's name, for the error.
     * @return list<string>
     *
     * @throws InvalidArgumentException When the value is neither text nor a list of text.
     */
    private static function lines(mixed $value, string $key): array
    {
        $lines = match (true) {
            $value === null => [],
            is_string($value) => preg_split('/\R/', $value) ?: [],
            is_array($value) => array_values($value),
            default => throw new InvalidArgumentException("The brand value '{$key}' must be text or a list of text."),
        };

        $kept = [];
        foreach ($lines as $line) {
            if (! is_string($line)) {
                throw new InvalidArgumentException("The brand value '{$key}' must be text or a list of text.");
            }

            if (trim($line) !== '') {
                $kept[] = trim($line);
            }
        }

        return $kept;
    }
}
