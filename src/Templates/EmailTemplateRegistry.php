<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Templates;

use InvalidArgumentException;
use UAMSWeb\Aether\EmailBuilder\EmailSets;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;

/**
 * The email templates a campaign can be built from, filled by the add-on and by the host at boot.
 *
 * A template is declared once: a handle, a label, a layout view, the email sets
 * it allows and a preflight profile name. The add-on registers its own templates
 * from its provider; a host registers more from its provider's `boot()`, or lists
 * them under `aether-email-builder.templates`. Each template becomes a blueprint of
 * the campaign collection ({@see TemplateBlueprints}), so the blueprint is the lock.
 */
final class EmailTemplateRegistry
{
    /**
     * The registered templates, by handle, in registration order.
     *
     * @var array<string, EmailTemplate>
     */
    private array $templates = [];

    /**
     * Use the email sets a template's set list is checked against.
     *
     * @param  EmailSets  $sets  The add-on's email set registry.
     */
    public function __construct(private readonly EmailSets $sets) {}

    /**
     * Register a template.
     *
     * @param  string  $handle  The template's handle, which is also its blueprint's handle.
     * @param  string  $label  The name the template picker shows.
     * @param  string  $layout  The view that lays the compiled email out.
     * @param  array<mixed>  $sets  The email set handles the template offers; the field lists them in the registry's order.
     * @param  string  $profile  The name of the preflight profile that applies to the template.
     * @return EmailTemplate The registered template.
     *
     * @throws InvalidArgumentException When the handle is malformed or taken, the label or layout is empty, or a set is not an offered email set.
     */
    public function register(string $handle, string $label, string $layout, array $sets, string $profile = 'default'): EmailTemplate
    {
        // Refuse a handle that cannot be a blueprint handle
        if (preg_match('/\A[a-z][a-z0-9_]*\z/', $handle) !== 1) {
            throw new InvalidArgumentException("An email template handle is lowercase letters, digits and underscores, starting with a letter; got '{$handle}'.");
        }

        // Refuse a second template under a handle
        if (isset($this->templates[$handle])) {
            throw new InvalidArgumentException("The email template '{$handle}' is already registered.");
        }

        // Refuse an empty label, layout or profile
        foreach (['label' => $label, 'layout' => $layout, 'profile' => $profile] as $name => $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException("The email template '{$handle}' needs a {$name}.");
            }
        }

        // Refuse a template that allows no set
        if ($sets === []) {
            throw new InvalidArgumentException("The email template '{$handle}' allows no email set.");
        }

        // Refuse a set the email content field does not offer
        $offered = $this->offeredSets();
        $allowed = [];
        foreach ($sets as $set) {
            if (! is_string($set) || ! in_array($set, $offered, true)) {
                $name = is_scalar($set) ? (string) $set : get_debug_type($set);

                throw new InvalidArgumentException("The email template '{$handle}' names the set '{$name}', which is not an email set the field offers: it is unknown, or turned off by `aether-email-builder.email_blocks.disabled` or `aether-page-builder.sets.disabled`.");
            }

            $allowed[] = $set;
        }

        return $this->templates[$handle] = new EmailTemplate($handle, $label, $layout, array_values(array_unique($allowed)), $profile);
    }

    /**
     * Whether a template is registered under a handle.
     *
     * @param  string  $handle  The template's handle.
     */
    public function has(string $handle): bool
    {
        return isset($this->templates[$handle]);
    }

    /**
     * The template registered under a handle, or null.
     *
     * @param  string  $handle  The template's handle.
     */
    public function find(string $handle): ?EmailTemplate
    {
        return $this->templates[$handle] ?? null;
    }

    /**
     * Every registered template, in registration order.
     *
     * @return list<EmailTemplate>
     */
    public function all(): array
    {
        return array_values($this->templates);
    }

    /**
     * The set handles the email content field offers now, after both disabled lists.
     *
     * @return list<string>
     */
    public function offeredSets(): array
    {
        // Collect the handles of every group the registry lists
        $handles = [];
        foreach ($this->sets->registry()->grouped(BlockRegistry::SET) as $group) {
            $entries = is_array($group['sets'] ?? null) ? $group['sets'] : [];
            foreach (array_keys($entries) as $handle) {
                $handles[] = (string) $handle;
            }
        }

        return $handles;
    }
}
