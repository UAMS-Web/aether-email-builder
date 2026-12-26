<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dns;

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
            throw new DnsLookupFailed("The DNS lookup of '{$host}' failed.");
        }

        /** @var array<array<string, mixed>> $records PHP returns each record as an array keyed by name */
        return self::texts($records);
    }

    /**
     * The text of each TXT record `dns_get_record()` returned.
     *
     * @param  array<array<string, mixed>>  $records  The records.
     * @return list<string>
     */
    public static function texts(array $records): array
    {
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
