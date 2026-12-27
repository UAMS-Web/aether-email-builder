<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use Statamic\Entries\Entry as EntryObject;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\EmailBuilder\Compiler\BlockNumber;
use UAMSWeb\Aether\EmailBuilder\Links\LinkPass;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Templates\TemplateBlueprints;

/**
 * Blocks a link a reader cannot follow, or one that would identify the reader, and warns on one that is not HTTPS.
 *
 * Each link is read as the link pass writes it: absolute, and tagged with the campaign's UTM
 * values. A link is blocked when its address is empty, a script, not an absolute web, mailto or
 * tel address, or carries a per-recipient value; and when it points at an entry that is not
 * published, which every reader would find missing. Each finding names the block.
 */
final readonly class Links implements PreflightRule
{
    /**
     * The rule's identifier.
     */
    public const string ID = 'generic.links';

    /**
     * Why a link must be absolute, for the address findings.
     */
    private const string ABSOLUTE = 'RFC 3986 section 4.3: a link read outside its site, as in an email, needs an absolute URI';

    /**
     * Why a link must not identify its reader.
     */
    private const string AGGREGATE = "The add-on's tracking rule: campaign links are measured in aggregate only, never per recipient (aether-email-builder#18)";

    /**
     * Check every link in the campaign's blocks.
     *
     * @param  PreflightCampaign  $campaign  The campaign.
     * @return list<Finding>
     */
    public function check(PreflightCampaign $campaign): array
    {
        // Check each link as the pass writes it, and quote it as the author wrote it
        $written = LinkPass::links($campaign->source->blocks);
        $findings = [];
        foreach (LinkPass::links(LinkPass::apply($campaign->source->blocks, $campaign->source->links)) as $position => $link) {
            $finding = self::finding(self::name($link), $link['url'], $written[$position]['url'] ?? $link['url'], [$campaign->unsubscribe, ...$campaign->source->links->placeholders]);
            if ($finding instanceof Finding) {
                $findings[] = $finding;
            }
        }

        return [...$findings, ...$this->unpublished($campaign)];
    }

    /**
     * The finding for one link, or null when it is a link a reader can follow.
     *
     * @param  string  $name  How the finding names the link.
     * @param  string  $url  The link's address, as the link pass wrote it.
     * @param  string  $written  The link's address, as the author wrote it, which the finding quotes.
     * @param  list<string>  $placeholders  The sending service's placeholders, which a link may be.
     */
    private static function finding(string $name, string $url, string $written, array $placeholders): ?Finding
    {
        $address = trim($url);
        if ($address === '') {
            return Finding::blocker(self::ID, "{$name} has no address. A link to an entry that was deleted has none.", self::ABSOLUTE);
        }

        // A script runs in the reader's mail client or browser, and clients that do not run it leave a dead link
        if (preg_match('/\A\s*(?:javascript|vbscript|data)\s*:/i', $address) === 1) {
            return Finding::blocker(self::ID, "{$name} is a script address. Link to a page instead.", 'OWASP Cross Site Scripting Prevention Cheat Sheet: a link never carries a javascript: URL');
        }

        // The sending service's own placeholders are links it fills, the same for every reader
        if (in_array($address, $placeholders, true)) {
            return null;
        }

        if (str_contains($address, '%%merge:') || str_contains($address, '{{') || preg_match('/(?<![\w\]])\[[a-z][\w ]*(?:,fallback=[^\]]*)?\]/i', $address) === 1) {
            return Finding::blocker(self::ID, "{$name} carries a per-recipient value ({$written}). Link to the same address for every reader.", self::AGGREGATE);
        }

        if (preg_match('/\A(?:mailto|tel):\S/i', $address) === 1 || str_starts_with($address, '#')) {
            return null;
        }

        if (preg_match('#\Ahttps?://#i', $address) !== 1 || filter_var(self::ascii($address), FILTER_VALIDATE_URL) === false) {
            return Finding::blocker(self::ID, "{$name} goes to '{$written}', which is not an absolute https, mailto or tel address.", self::ABSOLUTE);
        }

        if (preg_match('#\Ahttp://#i', $address) === 1) {
            return Finding::warning(self::ID, "{$name} goes to '{$written}', which is not HTTPS. Use the https address.", "RFC 2818 (HTTP over TLS): a reader's browser warns on, or upgrades, a link that is not HTTPS");
        }

        return null;
    }

    /**
     * Block each link in the campaign's rich text that points at an entry that is not published.
     *
     * Bard writes such a link as the entry's path, published or not, so this reads the content
     * as saved, where each one is a `statamic://entry::` reference, and numbers the blocks the
     * way Bard does: each set is a block, and each run of text between sets is one.
     *
     * @param  PreflightCampaign  $campaign  The campaign.
     * @return list<Finding>
     */
    private function unpublished(PreflightCampaign $campaign): array
    {
        // Read the content as the editor holds it in live preview, where it is a supplement, else as saved
        $entry = $campaign->entry;
        $field = TemplateBlueprints::CONTENT_FIELD;
        $nodes = $entry?->hasSupplement($field) ? $entry->getSupplement($field) : $entry?->value($field);
        if (! is_array($nodes)) {
            return [];
        }

        $findings = [];
        $index = -1;
        $inText = false;
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            // A set is a block of its own; a hidden set is not compiled, so it is not counted
            if (($node['type'] ?? null) === 'set') {
                if ((is_array($node['attrs'] ?? null) ? ($node['attrs']['enabled'] ?? true) : true) !== false) {
                    $index++;
                    $inText = false;
                }

                continue;
            }

            if (! $inText) {
                $index++;
                $inText = true;
            }

            foreach (self::entryLinks($node) as $id) {
                // Read the localization in the campaign's site, which is the one Bard links to
                $entry = Entry::find($id);
                if (! $entry instanceof EntryObject) {
                    continue;
                }

                $locale = $campaign->entry->locale();
                $localized = is_string($locale) ? $entry->in($locale) : null;
                $entry = $localized instanceof EntryObject ? $localized : $entry;

                $status = $entry->status();
                if (is_string($status) && $status !== 'published') {
                    $title = $entry->value('title');
                    $label = is_string($title) && $title !== '' ? $title : $id;
                    $findings[] = Finding::blocker(self::ID, BlockNumber::label($index)."'s rich text links to the entry '{$label}', which is {$status}. Publish it, or link elsewhere.", 'A link to an entry that is not published answers every reader with a missing page');
                }
            }
        }

        return $findings;
    }

    /**
     * The id of each entry a node's links point at.
     *
     * @param  array<array-key, mixed>  $node  A Bard node.
     * @return list<string>
     */
    private static function entryLinks(array $node): array
    {
        $ids = [];
        array_walk_recursive($node, function (mixed $value, int|string $key) use (&$ids): void {
            if ($key === 'href' && is_string($value) && preg_match('/\Astatamic:\/\/entry::([^?#]+)/', $value, $match) === 1) {
                $ids[] = $match[1];
            }
        });

        return array_values(array_unique($ids));
    }

    /**
     * An address with each character outside ASCII percent-encoded, as a browser sends it, so the URL check reads it.
     *
     * @param  string  $address  The address.
     */
    private static function ascii(string $address): string
    {
        return (string) preg_replace_callback('/[^\x00-\x7F]+/', fn (array $match): string => rawurlencode($match[0]), $address);
    }

    /**
     * How a finding names a link: its block, kind and text.
     *
     * @param  array{block: int, kind: string, url: string, text: string}  $link  The link.
     */
    public static function name(array $link): string
    {
        $text = $link['text'] === '' ? '' : " '{$link['text']}'";

        return match ($link['kind']) {
            'button' => BlockNumber::label($link['block']).", the button{$text},",
            'content item' => BlockNumber::label($link['block'])."'s listed item{$text}",
            default => BlockNumber::label($link['block'])."'s rich-text link{$text}",
        };
    }
}
