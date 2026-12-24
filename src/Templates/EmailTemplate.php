<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Templates;

/**
 * One registered email template: what an editor may build, and how it is laid out.
 */
final readonly class EmailTemplate
{
    /**
     * Describe a template.
     *
     * @param  string  $handle  The template's handle, which is also its blueprint's handle, such as `newsletter`.
     * @param  string  $label  The name the template picker shows, such as `Newsletter`.
     * @param  string  $layout  The view that lays the compiled email out, such as `aether-email-builder::email.layouts.newsletter`.
     * @param  list<string>  $sets  The email set handles the template's blueprint offers, in picker order.
     * @param  string  $profile  The name of the preflight profile that applies to the template.
     */
    public function __construct(
        public string $handle,
        public string $label,
        public string $layout,
        public array $sets,
        public string $profile,
    ) {}
}
