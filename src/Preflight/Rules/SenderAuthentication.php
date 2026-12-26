<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use Illuminate\Support\Facades\Cache;
use RuntimeException;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Sender;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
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
        try {
            if (! $this->has($domain, 'v=spf1')) {
                $findings[] = Finding::blocker(self::ID, "The sender's domain, {$domain}, publishes no SPF record. Ask whoever runs its DNS to add one that includes the sending service.", self::AUTHORITY);
            }

            if (! $this->has('_dmarc.'.$domain, 'v=DMARC1')) {
                $findings[] = Finding::blocker(self::ID, "The sender's domain, {$domain}, publishes no DMARC record at _dmarc.{$domain}. Ask whoever runs its DNS to add one.", self::AUTHORITY);
            }

            $selectors = $this->dkimSelectors[$domain] ?? [];
            if ($selectors === []) {
                $findings[] = Finding::blocker(self::ID, "No DKIM selector is configured for {$domain}, so its DKIM key cannot be checked. Add the selector the sending service signs with to the `sending.dkim_selectors` config.", self::AUTHORITY);
            }

            foreach ($selectors as $selector) {
                if (! $this->has("{$selector}._domainkey.{$domain}", 'p=')) {
                    $findings[] = Finding::blocker(self::ID, "The sender's domain, {$domain}, publishes no DKIM key at {$selector}._domainkey.{$domain}. Ask whoever runs its DNS to add the key the sending service gives.", self::AUTHORITY);
                }
            }
        } catch (RuntimeException $runtimeException) {
            return [Finding::blocker(self::ID, "The sender's domain, {$domain}, could not be checked: {$runtimeException->getMessage()} Try again shortly.", self::AUTHORITY)];
        }

        return $findings;
    }

    /**
     * Whether a host has a TXT record that starts with a tag, or for a DKIM key holds it.
     *
     * @param  string  $host  The host.
     * @param  string  $tag  The tag, such as `v=spf1`.
     *
     * @throws RuntimeException When the lookup fails.
     */
    private function has(string $host, string $tag): bool
    {
        /** @var list<string> $records */
        $records = Cache::remember('aether-email-builder:dns-txt:'.$host, self::CACHE_SECONDS, fn (): array => $this->dns->txt($host));
        foreach ($records as $record) {
            $record = ltrim($record);
            $found = $tag === 'p=' ? preg_match('/(?:\A|;)\s*p=[A-Za-z0-9+\/=]+/', $record) === 1 : stripos($record, $tag) === 0;
            if ($found) {
                return true;
            }
        }

        return false;
    }
}
