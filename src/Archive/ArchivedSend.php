<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Archive;

/**
 * What an archive page shows of a send, as it was frozen.
 */
final readonly class ArchivedSend
{
    /**
     * Hold the frozen parts.
     *
     * @param  string  $site  The handle of the site it was sent from.
     * @param  string  $subject  The subject line, with merge placeholders.
     * @param  string  $preheader  The preview text, with merge placeholders.
     * @param  string  $html  The compiled HTML document, with merge placeholders.
     * @param  array<string, string>  $sharedValues  The merge values that are the same for every recipient, by handle.
     */
    public function __construct(
        public string $site,
        public string $subject,
        public string $preheader,
        public string $html,
        public array $sharedValues = [],
    ) {}
}
