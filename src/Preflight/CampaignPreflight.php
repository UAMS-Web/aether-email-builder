<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight;

use InvalidArgumentException;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignSource;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;

/**
 * Check a campaign against every preflight rule before it is sent.
 *
 * A campaign that cannot be read or compiled is not an error here but a
 * blocker, so the editor sees why alongside everything else the rules found.
 */
final readonly class CampaignPreflight
{
    /**
     * The rule identifier of a campaign that cannot be read.
     */
    public const string UNREADABLE = 'campaign.readable';

    /**
     * The rule identifier of a campaign that does not compile.
     */
    public const string UNCOMPILABLE = 'campaign.compiles';

    /**
     * The authority of the two campaign-level blockers.
     */
    private const string COMPILER = 'The email compiler: only a campaign it can compile can be sent';

    /**
     * Hold the compiler and the rules.
     *
     * @param  CampaignCompiler  $compiler  The compiler that reads and compiles a campaign.
     * @param  PreflightRules  $rules  The rules to check against.
     */
    public function __construct(
        private CampaignCompiler $compiler,
        private PreflightRules $rules,
    ) {}

    /**
     * Check a campaign entry.
     *
     * @param  Entry  $entry  The campaign.
     * @param  CompiledCampaign|null  $frozen  The compiled parts of a send already frozen, which the rules see in place of a new compile.
     * @param  list<array<string, mixed>>|null  $blocks  The blocks it was compiled from, which the rules see in place of reading the content again.
     */
    public function check(Entry $entry, ?CompiledCampaign $frozen = null, ?array $blocks = null): PreflightResult
    {
        try {
            $source = $this->compiler->read($entry, $blocks);
        } catch (InvalidArgumentException $invalidArgumentException) {
            return new PreflightResult([Finding::blocker(self::UNREADABLE, $invalidArgumentException->getMessage(), self::COMPILER)]);
        }

        return $this->checkSource($source, $entry, $frozen);
    }

    /**
     * Check what a campaign is compiled from.
     *
     * @param  CampaignSource  $source  The campaign's template, blocks, brand values and text.
     * @param  Entry|null  $entry  The entry it was read from, if any.
     * @param  CompiledCampaign|null  $frozen  The compiled parts of a send already frozen, which the rules see in place of a new compile.
     */
    public function checkSource(CampaignSource $source, ?Entry $entry = null, ?CompiledCampaign $frozen = null): PreflightResult
    {
        // Compile it, unless it is frozen, keeping the reason it does not compile as a blocker
        $findings = [];
        $compiled = null;
        try {
            $compiled = $frozen ?? $this->compiler->compileSource($source);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $findings[] = Finding::blocker(self::UNCOMPILABLE, $invalidArgumentException->getMessage(), self::COMPILER);
        }

        // Run every rule, which sees the compiled parts only when there are some
        $campaign = new PreflightCampaign($source, $compiled instanceof CompiledCampaign ? $compiled : null, $entry, $this->compiler->unsubscribePlaceholder());
        foreach ($this->rules->all() as $rule) {
            array_push($findings, ...$rule->check($campaign));
        }

        return new PreflightResult($findings);
    }
}
