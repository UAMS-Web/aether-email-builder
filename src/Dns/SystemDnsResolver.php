<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dns;

use RuntimeException;

/**
 * Looks up TXT records through PHP's own resolver.
 */
final readonly class SystemDnsResolver implements DnsResolver
{
    /**
     * {@inheritDoc}
     */
    public function txt(string $host): array
    {
        $records = @dns_get_record($host, DNS_TXT);
        if ($records === false) {
            throw new RuntimeException("The DNS lookup of '{$host}' failed.");
        }

        $texts = [];
        foreach ($records as $record) {
            // A long record arrives in parts, which together are the one record
            $entries = $record['entries'] ?? null;
            $text = is_array($entries) ? implode('', array_filter($entries, is_string(...))) : ($record['txt'] ?? null);
            if (is_string($text)) {
                $texts[] = $text;
            }
        }

        return $texts;
    }
}
