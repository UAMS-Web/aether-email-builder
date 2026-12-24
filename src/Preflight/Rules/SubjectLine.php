<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;

/**
 * Check the subject line: present, no reply or forward prefix, not too long, not all capitals.
 */
final readonly class SubjectLine implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.subject';

    /**
     * The authority for a subject that suggests a conversation that never happened.
     */
    private const string DECEPTIVE = 'CAN-SPAM Act, 15 U.S.C. 7704(a)(2): a subject heading must not mislead the recipient about the message';

    /**
     * The authority for a subject that only reads poorly.
     */
    private const string HYGIENE = 'Email guardrail catalog, subject and preheader hygiene (UAMS-Web/aether-email-builder#16)';

    /**
     * Hold the longest subject that does not warn.
     *
     * @param  int  $maxLength  The most characters a subject may have before a mail client cuts it off.
     */
    public function __construct(private int $maxLength) {}

    /**
     * {@inheritDoc}
     */
    public function check(PreflightCampaign $campaign): array
    {
        $subject = trim($campaign->source->subject);
        if ($subject === '') {
            return [Finding::blocker(self::ID, 'The campaign has no subject. Add a subject.', 'A mail client lists a message by its subject, so a campaign without one cannot be sent')];
        }

        // A reply or forward prefix claims an exchange that never happened
        $findings = [];
        if (preg_match('/^\s*(re|fwd?)\s*:/i', $subject, $prefix) === 1) {
            $findings[] = Finding::blocker(self::ID, "The subject starts with '{$prefix[0]}', which suggests a reply or forward. Remove it.", self::DECEPTIVE);
        }

        $length = mb_strlen($subject);
        if ($length > $this->maxLength) {
            $findings[] = Finding::warning(self::ID, "The subject is {$length} characters, over {$this->maxLength}, so mail clients will cut it off. Shorten it.", self::HYGIENE);
        }

        // Two or more words of capitals, so a lone acronym does not count
        if (preg_match_all('/\p{Lu}{2,}/u', $subject) >= 2 && preg_match('/\p{Ll}/u', $subject) !== 1) {
            $findings[] = Finding::warning(self::ID, 'The subject is all capitals, which reads as shouting and is often filtered as spam. Use sentence case.', self::HYGIENE);
        }

        return $findings;
    }
}
