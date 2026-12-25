<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Signup;

use Statamic\Facades\Site as Sites;
use Statamic\Sites\Site;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;

/**
 * Resolves the brand a public signup page or email carries: the sending site's, through the
 * same {@see BrandResolver} the campaign compiler uses, so the two cannot differ.
 */
final readonly class PublicBrand
{
    /**
     * The resolver.
     *
     * @param  BrandResolver  $brands  The brand resolver the compiler uses.
     * @param  EmailTemplateRegistry  $templates  The registered email templates.
     * @param  SignupSettings  $settings  The signup settings, naming the template whose profile the brand is resolved for.
     */
    public function __construct(
        private BrandResolver $brands,
        private EmailTemplateRegistry $templates,
        private SignupSettings $settings,
    ) {}

    /**
     * The site of a handle, or the default site when the handle names none.
     */
    public function site(?string $handle): Site
    {
        $site = is_string($handle) ? Sites::get($handle) : null;

        return $site instanceof Site ? $site : Sites::default();
    }

    /**
     * The brand of the site of a handle, or of the default site when the handle names none.
     *
     * Resolved for the signup template, whose profile picks the footer notices. With no such
     * template registered, the brand is the site's name alone.
     */
    public function for(?string $handle): BrandValues
    {
        $site = $this->site($handle);
        $template = $this->templates->find($this->settings->template);

        return $template instanceof EmailTemplate ? $this->brands->resolve($site, $template) : new BrandValues((string) $site->name());
    }
}
