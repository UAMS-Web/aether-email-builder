<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

/**
 * A campaign compiled for sending: its subject, preheader, HTML part and plain-text part.
 *
 * Both parts are compiled from the same block tree each time they are asked for,
 * and neither is stored on the campaign.
 */
final readonly class CompiledCampaign
{
    /**
     * Hold the compiled parts.
     *
     * @param  string  $subject  The subject line.
     * @param  string  $preheader  The preview text a mail client shows after the subject.
     * @param  CompiledEmail  $html  The HTML part, with its size.
     * @param  string  $text  The plain-text part.
     */
    public function __construct(
        public string $subject,
        public string $preheader,
        public CompiledEmail $html,
        public string $text,
    ) {}
}
