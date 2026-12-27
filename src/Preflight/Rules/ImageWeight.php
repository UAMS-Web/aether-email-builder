<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Compiler\BlockNumber;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Warn about an image picked from the container whose file is heavier than its limit, naming it and its size.
 *
 * A still image is resized before it is sent, so its uploaded size is an upper bound on
 * what a reader downloads; an animated GIF is sent as uploaded, and has its own limit. An
 * image given by URL has no known size and is not checked.
 */
final readonly class ImageWeight implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.image_weight';

    /**
     * Hold the limits, in bytes.
     *
     * @param  int  $maxBytes  The heaviest still image that does not warn.
     * @param  int  $animatedMaxBytes  The heaviest animated GIF that does not warn.
     */
    public function __construct(private int $maxBytes, private int $animatedMaxBytes) {}

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        $findings = [];
        foreach ($campaign->source->blocks as $index => $block) {
            $bytes = $block['asset_bytes'] ?? null;
            $asset = $block['asset_id'] ?? null;
            if (($block['type'] ?? null) !== 'email_image' || ! is_int($bytes) || ! is_string($asset)) {
                continue;
            }

            // Compare it with the limit for its kind
            $animated = ($block['asset_animated'] ?? false) === true;
            $limit = $animated ? $this->animatedMaxBytes : $this->maxBytes;
            if ($bytes > $limit) {
                $kind = $animated ? 'an animated image' : 'an image';
                $findings[] = Finding::warning(
                    self::ID,
                    BlockNumber::label($index).", {$kind}, uses '{$asset}', which is ".number_format($bytes).' bytes, over the '.number_format($limit).' byte limit. Use a smaller file, so the email loads quickly on a phone.',
                    'Email guardrail catalog, image weight (UAMS-Web/aether-email-builder#11)',
                );
            }
        }

        return $findings;
    }
}
