<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Warn when the preheader is missing, or too long to show whole after the subject.
 */
final readonly class Preheader implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.preheader';

    /**
     * The authority the rule cites.
     */
    private const string AUTHORITY = 'Email guardrail catalog, subject and preheader hygiene (UAMS-Web/aether-email-builder#16)';

    /**
     * Hold the longest preheader that does not warn.
     *
     * @param  int  $maxLength  The most characters a preheader may have before a mail client cuts it off.
     */
    public function __construct(private int $maxLength) {}

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        $preheader = trim($campaign->source->preheader);
        if ($preheader === '') {
            return [Finding::warning(self::ID, 'The campaign has no preheader, so mail clients show the first text they find after the subject. Add a preheader.', self::AUTHORITY)];
        }

        $length = mb_strlen($preheader);

        return $length > $this->maxLength
            ? [Finding::warning(self::ID, "The preheader is {$length} characters, over {$this->maxLength}, so mail clients will cut it off. Shorten it.", self::AUTHORITY)]
            : [];
    }
}
