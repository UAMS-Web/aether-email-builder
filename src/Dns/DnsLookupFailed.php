<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Dns;

use RuntimeException;

/**
 * A DNS lookup that did not answer, as distinct from one that answered with no records.
 */
final class DnsLookupFailed extends RuntimeException {}
