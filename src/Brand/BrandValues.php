<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Brand;

use InvalidArgumentException;

/**
 * The sending site's identity, as a compiled campaign shows it in its header and footer.
 *
 * Every value comes from the site, never from the campaign, so no field on a
 * campaign can change the lockup or remove the footer.
 */
final readonly class BrandValues
{
    /**
     * Hold the brand values of one site.
     *
     *
     * @param  string  $siteName  The site's name, shown in the header and the footer.
     * @param  ?string  $logoUrl  The absolute address of the site's logo lockup, or null for the name alone.
     * @param  string  $logoAlt  The logo's alternative text.
     * @param  ?string  $parentName  The parent entity's name, for a site that is part of one, or null.
     * @param  ?string  $parentLogoUrl  The absolute address of the parent entity's lockup, or null for its name alone.
     * @param  list<string>  $postalAddress  The physical postal address, one line each; empty when the site has none.
     * @param  string  $postalAddressSource  Where the postal address is kept, named so an editor can fix a missing one.
     * @param  list<string>  $notices  Notices the footer must carry for the template, such as a non-discrimination notice, one paragraph each.
     *
     * @throws InvalidArgumentException When a parent lockup is given without the parent's name.
     */
    public function __construct(
        public string $siteName,
        public ?string $logoUrl = null,
        public string $logoAlt = '',
        public ?string $parentName = null,
        public ?string $parentLogoUrl = null,
        public array $postalAddress = [],
        public string $postalAddressSource = '',
        public array $notices = [],
    ) {
        if ($parentLogoUrl !== null && ($parentName === null || trim($parentName) === '')) {
            throw new InvalidArgumentException("A parent entity's lockup needs the parent entity's name, which is its alternative text.");
        }
    }

    /**
     * Whether the site has a postal address to put in the footer.
     */
    public function hasPostalAddress(): bool
    {
        // A line of only spaces is no address, whichever resolver gave it
        return array_filter($this->postalAddress, fn (string $line): bool => trim($line) !== '') !== [];
    }

    /**
     * The logo's alternative text where the site's name stands under it as text.
     *
     * Empty when the text is blank or only the name, so a screen reader does not read the name twice.
     */
    public function logoAltBesideName(): string
    {
        $alt = trim($this->logoAlt);

        return $alt === trim($this->siteName) ? '' : $alt;
    }
}
