<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Warn when the compiled HTML is near, or past, the size at which Gmail cuts a message off.
 *
 * What is cut is the end of the email, where the postal address and the
 * unsubscribe link are. The sending service adds its own tracking after this
 * check, so the warning starts below the limit.
 */
final readonly class MessageSize implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.message_size';

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        // A campaign that does not compile has no size, and its own blocker
        $compiled = $campaign->compiled;
        if (! $compiled instanceof CompiledCampaign || ! $compiled->html->nearsClipping()) {
            return [];
        }

        $size = intdiv($compiled->html->bytes, 1024);
        $limit = intdiv(CompiledEmail::CLIP_BYTES, 1024);

        return [Finding::warning(
            self::ID,
            "The email's HTML is {$size} KB. Gmail cuts a message off at about {$limit} KB and hides the rest, which ends with the unsubscribe link. Remove blocks, or split the campaign in two.",
            'Email guardrail catalog, Gmail message clipping (UAMS-Web/aether-email-builder#134)',
        )];
    }
}
