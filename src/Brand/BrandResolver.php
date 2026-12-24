<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Brand;

use Statamic\Sites\Site;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;

/**
 * Finds a sending site's brand values.
 *
 * The add-on binds {@see ConfigBrandResolver}, which reads the
 * `aether-email-builder.brand` config. A host that keeps its brand values
 * elsewhere, such as in its own globals or an organization entry, binds its own
 * implementation in a service provider.
 */
interface BrandResolver
{
    /**
     * The brand values a campaign from a site, on a template, carries.
     *
     * @param  Site  $site  The sending site.
     * @param  EmailTemplate  $template  The campaign's template, whose preflight profile can call for notices.
     */
    public function resolve(Site $site, EmailTemplate $template): BrandValues;
}
