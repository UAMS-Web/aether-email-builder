<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use Illuminate\Support\Facades\Cache;
use RuntimeException;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dns\DnsLookupFailed;
use UAMSWeb\Aether\EmailBuilder\Dns\DnsResolver;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Block a campaign whose sender's domain does not publish SPF, DKIM and DMARC records.
 *
 * It checks the domain of the sender the campaign picked: an SPF record at the domain, a DMARC
 * record at `_dmarc.` the domain, and a DKIM key at each selector the `sending.dkim_selectors`
 * config names for the domain. A domain with no selector configured cannot pass, because DKIM
 * cannot be checked without one. A lookup that fails blocks too: an unchecked domain is not a
 * passing one. Answers are cached for ten minutes, so live preview does not query DNS on every
 * refresh. A campaign with no sender picked is left to the send action, which refuses it.
 */
final readonly class SenderAuthentication implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.sender_authentication';

    /**
     * The authority the rule enforces.
     */
    private const string AUTHORITY = 'Gmail and Yahoo bulk sender requirements (2024): a sending domain publishes SPF, DKIM and DMARC';

    /**
     * How long a lookup's answer is kept, in seconds.
     */
    private const int CACHE_SECONDS = 600;

    /**
     * How long an answer with no records is kept, in seconds.
     */
    private const int EMPTY_CACHE_SECONDS = 60;

    /**
     * An SPF record: `v=spf1` alone or before a space (RFC 7208, section 4.5).
     */
    private const string SPF = '/\Av=spf1(?:\s|\z)/i';

    /**
     * A DMARC record: `v=DMARC1` first, in that case, with optional space around `=` (RFC 7489, section 6.4).
     */
    private const string DMARC = '/\Av\s*=\s*DMARC1\s*(?:;|\z)/';

    /**
     * A DKIM record with a key: a non-empty `p=` tag, with optional space around `=` (RFC 6376, section 3.2).
     */
    private const string DKIM_KEY = '/(?:\A|;)\s*p\s*=\s*[A-Za-z0-9+\/]/';

    /**
     * The rule.
     *
     * @param  DnsResolver  $dns  Looks up TXT records.
     * @param  Senders  $senders  The approved senders.
     * @param  array<string, list<string>>  $dkimSelectors  The DKIM selectors of each sending domain, by domain.
     */
    public function __construct(
        private DnsResolver $dns,
        private Senders $senders,
        private array $dkimSelectors,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        $entry = $campaign->entry;
        $handle = $entry?->hasSupplement('sender') ? $entry->getSupplement('sender') : $entry?->value('sender');
        $sender = is_string($handle) ? $this->senders->find($handle) : null;
        if (! $sender instanceof Sender) {
            return [];
        }

        $domain = strtolower(substr($sender->email, (int) strrpos($sender->email, '@') + 1));
        $findings = [];

        // SPF and DMARC: exactly one record, since receivers treat two as an error or as none
        $checks = [
            [$domain, self::SPF, 'SPF', '', ' that includes the sending service'],
            ['_dmarc.'.$domain, self::DMARC, 'DMARC', " at _dmarc.{$domain}", ''],
        ];
        foreach ($checks as [$host, $pattern, $kind, $at, $including]) {
            $count = $this->count($host, $pattern, $domain, $findings);
            if ($count === 0) {
                $findings[] = Finding::blocker(self::ID, "The sender's domain, {$domain}, publishes no {$kind} record{$at}. Ask whoever runs its DNS to add one{$including}.", self::AUTHORITY);
            } elseif ($count > 1) {
                $findings[] = Finding::blocker(self::ID, "The sender's domain, {$domain}, publishes {$count} {$kind} records{$at}, and receivers treat more than one as none. Ask whoever runs its DNS to merge them into one.", self::AUTHORITY);
            }
        }

        // DKIM: a key at each selector the sending service signs with
        $selectors = $this->dkimSelectors[$domain] ?? [];
        if ($selectors === []) {
            $findings[] = Finding::blocker(self::ID, "No DKIM selector is configured for {$domain}, so its DKIM key cannot be checked. Add the selector the sending service signs with to the `sending.dkim_selectors` config.", self::AUTHORITY);
        }

        foreach ($selectors as $selector) {
            $host = "{$selector}._domainkey.{$domain}";
            if ($this->count($host, self::DKIM_KEY, $domain, $findings) === 0) {
                $findings[] = Finding::blocker(self::ID, "The sender's domain, {$domain}, publishes no DKIM key at {$host}. Ask whoever runs its DNS to add the key the sending service gives.", self::AUTHORITY);
            }
        }

        return $findings;
    }

    /**
     * How many of a host's TXT records match a pattern, or null when the lookup failed.
     *
     * A failed lookup adds a finding naming the host, so the other checks still report.
     *
     * @param  string  $host  The host.
     * @param  string  $pattern  The pattern a record must match.
     * @param  string  $domain  The sender's domain, for the message.
     * @param  list<Finding>  $findings  The findings so far.
     */
    private function count(string $host, string $pattern, string $domain, array &$findings): ?int
    {
        try {
            $records = $this->records($host);
        } catch (DnsLookupFailed $dnsLookupFailed) {
            $findings[] = Finding::blocker(self::ID, "The sender's domain, {$domain}, could not be checked: {$dnsLookupFailed->getMessage()} Try again shortly.", self::AUTHORITY);

            return null;
        }

        return count(array_filter($records, static fn (string $record): bool => preg_match($pattern, trim($record)) === 1));
    }

    /**
     * A host's TXT records, kept for ten minutes, or for one minute when there are none.
     *
     * The shorter time lets a record just published be seen on the next check soon after.
     *
     * @param  string  $host  The host.
     * @return list<string>
     *
     * @throws DnsLookupFailed When the lookup fails, which is never kept.
     */
    private function records(string $host): array
    {
        $key = 'aether-email-builder:dns-txt:'.$host;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return array_values(array_filter($cached, is_string(...)));
        }

        try {
            $records = $this->dns->txt($host);
        } catch (DnsLookupFailed $dnsLookupFailed) {
            throw $dnsLookupFailed;
        } catch (RuntimeException $runtimeException) {
            throw new DnsLookupFailed($runtimeException->getMessage(), 0, $runtimeException);
        }

        Cache::put($key, $records, $records === [] ? self::EMPTY_CACHE_SECONDS : self::CACHE_SECONDS);

        return $records;
    }
}
