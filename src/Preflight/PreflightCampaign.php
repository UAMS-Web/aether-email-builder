<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight;

use Statamic\Entries\Entry;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignSource;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;

/**
 * The campaign a preflight rule checks: what it is compiled from, and what it compiled to.
 */
final readonly class PreflightCampaign
{
    /**
     * Hold the campaign under check.
     *
     * @param  CampaignSource  $source  Its template, blocks, brand values and text.
     * @param  CompiledCampaign|null  $compiled  Its compiled parts, or null when it does not compile.
     * @param  Entry|null  $entry  The entry, or null when blocks were checked without one. In live preview the editor's unsaved values are the entry's supplements, which `get()` and `value()` do not read; read a value from `$source`, or the supplement first.
     * @param  string  $unsubscribe  The unsubscribe link placeholder the compiler writes in the footer.
     */
    public function __construct(
        public CampaignSource $source,
        public ?CompiledCampaign $compiled = null,
        public ?Entry $entry = null,
        public string $unsubscribe = '[unsubscribe]',
    ) {}

    /**
     * The preflight profile of the campaign's template, which a rule can use to apply only to some templates.
     */
    public function profile(): string
    {
        return $this->source->template->profile;
    }
}
