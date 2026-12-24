<?php

declare(strict_types=1);

use Statamic\Facades\Site;
use Statamic\Sites\Site as SiteObject;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Brand\ConfigBrandResolver;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;

/**
 * The add-on reads a site's brand values from its config unless the host binds its own resolver.
 *
 * @command  vendor/bin/pest tests/Integration/BrandResolverTest.php
 */

/**
 * Resolve the default site's brand values from a brand config, for a template of a profile.
 *
 * @param  mixed  $config  The `aether-email-builder.brand` config.
 * @param  string  $profile  The template's preflight profile.
 */
function resolveBrand(mixed $config, string $profile = 'newsletter'): BrandValues
{
    $site = Site::default();
    if (! $site instanceof SiteObject) {
        throw new RuntimeException('There is no default site.');
    }

    return new ConfigBrandResolver($config)->resolve($site, new EmailTemplate('newsletter', 'Newsletter', 'layout', ['email_text'], $profile));
}

it('binds the config resolver, which a host can replace', function (): void {
    expect(app(BrandResolver::class))->toBeInstanceOf(ConfigBrandResolver::class);

    $hosted = new class implements BrandResolver
    {
        public function resolve(SiteObject $site, EmailTemplate $template): BrandValues
        {
            return new BrandValues('Hosted');
        }
    };
    app()->instance(BrandResolver::class, $hosted);

    expect(app(BrandResolver::class))->toBe($hosted);
});

it('takes the name from the site and the rest from the defaults', function (): void {
    $brand = resolveBrand(['default' => ['logo_url' => ' https://example.com/logo.png ', 'parent_name' => 'Parent', 'postal_address' => "100 Main Street\r\n\r\nSpringfield"]]);

    expect($brand->siteName)->toBe('Laravel')
        ->and($brand->logoUrl)->toBe('https://example.com/logo.png')
        ->and($brand->logoAlt)->toBe('Laravel')
        ->and($brand->parentName)->toBe('Parent')
        ->and($brand->parentLogoUrl)->toBeNull()
        ->and($brand->postalAddress)->toBe(['100 Main Street', 'Springfield'])
        ->and($brand->hasPostalAddress())->toBeTrue()
        ->and($brand->postalAddressSource)->toBe("the `aether-email-builder.brand` config for the site 'default'");
});

it('lets a site override the defaults', function (): void {
    $brand = resolveBrand([
        'default' => ['logo_alt' => 'Default', 'postal_address' => ['1 Default Way']],
        'sites' => ['default' => ['logo_alt' => 'Site logo', 'postal_address' => ['2 Site Road', ' ']], 'other' => ['logo_alt' => 'Other']],
    ]);

    expect($brand->logoAlt)->toBe('Site logo')
        ->and($brand->postalAddress)->toBe(['2 Site Road']);
});

it('reports no postal address when the site has none', function (mixed $config): void {
    expect(resolveBrand($config)->hasPostalAddress())->toBeFalse();
})->with([
    'no config' => [null],
    'an empty address' => [['default' => ['postal_address' => "  \n "]]],
]);

it('picks the notices of the template profile', function (): void {
    $config = ['default' => ['notices' => ['patient' => ['Notice one', 'Notice two'], 'newsletter' => 'Newsletter notice']]];

    expect(resolveBrand($config, 'patient')->notices)->toBe(['Notice one', 'Notice two'])
        ->and(resolveBrand($config, 'newsletter')->notices)->toBe(['Newsletter notice'])
        ->and(resolveBrand($config, 'internal')->notices)->toBe([]);
});

it('refuses a parent lockup with no parent name', function (): void {
    resolveBrand(['default' => ['parent_logo_url' => 'https://example.com/parent.png']]);
})->throws(InvalidArgumentException::class, "A parent entity's lockup needs the parent entity's name");

it('refuses a brand config not shaped as documented', function (mixed $config, string $message): void {
    expect(fn (): BrandValues => resolveBrand($config))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not a list' => ['brand', '`aether-email-builder.brand` config must be a list'],
    'defaults not a list' => [['default' => 'x'], 'brand.default` config must be a list'],
    'an unknown value' => [['default' => ['logo' => 'x']], "unknown value 'logo'"],
    'a logo that is not text' => [['default' => ['logo_url' => 5]], "brand value 'logo_url' must be text"],
    'an address that is a number' => [['default' => ['postal_address' => 5]], "brand value 'postal_address' must be text or a list"],
    'an address line that is not text' => [['default' => ['postal_address' => [['x']]]], "brand value 'postal_address' must be text or a list"],
    'notices not a list' => [['default' => ['notices' => 'x']], 'brand notices` config must be a list'],
]);
