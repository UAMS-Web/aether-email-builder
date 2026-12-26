<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dns;

use RuntimeException;

/**
 * Looks up a host's DNS TXT records, so a check of a sending domain can be tested without DNS.
 */
interface DnsResolver
{
    /**
     * The TXT records at a host, each as one string.
     *
     * @param  string  $host  The host name.
     * @return list<string> The records, empty when the host has none.
     *
     * @throws RuntimeException When the lookup itself fails, which is not the same as no records; `DnsLookupFailed` where the resolver can say so.
     */
    public function txt(string $host): array;
}
