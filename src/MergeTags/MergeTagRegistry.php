<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\MergeTags;

use InvalidArgumentException;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Rules\RegisteredMergeTags;

/**
 * The merge tags a campaign may use, and the passes that place and fill them.
 *
 * A campaign's author writes a tag as `{{ first_name }}`. Saving checks every tag against
 * this registry ({@see RegisteredMergeTags}); compiling
 * turns each registered tag into a placeholder, `%%merge:first_name%%`, in the one frozen
 * message; and {@see fill()} replaces every placeholder with a recipient's values. The
 * placeholder is distinct from the sending service's own (Sendy's `[unsubscribe]`), so the
 * service leaves it alone, and from Antlers, so no template parses it.
 *
 * The defaults are non-clinical: the recipient's first name and the sending site's name. A
 * host adds a tag from its provider's `boot()` with {@see register()}.
 */
final class MergeTagRegistry
{
    /**
     * A tag as an author writes it: anything between double braces.
     */
    public const string AUTHORED = '/\{\{\s*([^{}]*?)\s*\}\}/';

    /**
     * A placeholder as the compiled message carries it.
     */
    public const string PLACEHOLDER = '/%%merge:([a-z][a-z0-9_]*)%%/';

    /**
     * The registered tags, by handle.
     *
     * @var array<string, MergeTag>
     */
    private array $tags = [];

    /**
     * A registry holding the default tags.
     */
    public static function withDefaults(): self
    {
        return (new self)
            ->register(new MergeTag('first_name', "The recipient's first name.", 'Alex', 'there'))
            ->register(new MergeTag('site_name', 'The name of the site the campaign is sent from.', 'UAMS Health', 'us'));
    }

    /**
     * Register a tag, replacing one of the same handle.
     *
     * @param  MergeTag  $tag  The tag.
     */
    public function register(MergeTag $tag): self
    {
        $this->tags[$tag->handle] = $tag;

        return $this;
    }

    /**
     * The tag of a handle, or null when none is registered.
     *
     * @param  string  $handle  The handle.
     */
    public function find(string $handle): ?MergeTag
    {
        return $this->tags[$handle] ?? null;
    }

    /**
     * The registered tags, by handle.
     *
     * @return array<string, MergeTag>
     */
    public function all(): array
    {
        return $this->tags;
    }

    /**
     * The tags written in a text that are not registered, as written, once each.
     *
     * @param  string  $text  The text.
     * @return list<string>
     */
    public function unregistered(string $text): array
    {
        preg_match_all(self::AUTHORED, $text, $matches, PREG_SET_ORDER);

        $refused = [];
        foreach ($matches as $match) {
            if (! $this->find($match[1]) instanceof MergeTag) {
                $refused[$match[0]] = true;
            }
        }

        return array_keys($refused);
    }

    /**
     * The placeholder a tag compiles to.
     *
     * @param  string  $handle  The tag's handle.
     */
    public static function placeholder(string $handle): string
    {
        return "%%merge:{$handle}%%";
    }

    /**
     * Replace each registered tag in a text with its placeholder.
     *
     * A tag that is not registered is left as written; saving refuses one, and the compiled
     * text then shows it rather than an empty value.
     *
     * @param  string  $text  The text.
     */
    public function toPlaceholders(string $text): string
    {
        return preg_replace_callback(self::AUTHORED, fn (array $match): string => $this->find($match[1]) instanceof MergeTag ? self::placeholder($match[1]) : $match[0], $text) ?? $text;
    }

    /**
     * Fill every placeholder in a compiled campaign with a recipient's values.
     *
     * A value that is missing, empty or not text gets the tag's fallback. The HTML part gets
     * the value escaped; the subject, preheader and plain-text part get it as written.
     *
     * @param  CompiledCampaign  $campaign  The compiled campaign, with placeholders.
     * @param  array<string, mixed>  $values  The recipient's values, by tag handle.
     *
     * @throws InvalidArgumentException When the campaign holds a placeholder for a tag no longer registered.
     */
    public function fill(CompiledCampaign $campaign, array $values): CompiledCampaign
    {
        $value = function (string $handle) use ($values): string {
            $tag = $this->find($handle) ?? throw new InvalidArgumentException("The campaign uses the merge tag '{{ {$handle} }}', which is no longer registered.");
            $given = $values[$handle] ?? null;

            return is_scalar($given) && trim((string) $given) !== '' ? trim((string) $given) : $tag->fallback;
        };

        return self::replace($campaign, $value);
    }

    /**
     * Fill every placeholder with its tag's sample value, as a preview or test send shows it.
     *
     * A placeholder for a tag no longer registered is shown as the tag, so the preview points at it.
     *
     * @param  CompiledCampaign  $campaign  The compiled campaign, with placeholders.
     */
    public function fillSamples(CompiledCampaign $campaign): CompiledCampaign
    {
        return self::replace($campaign, fn (string $handle): string => $this->find($handle)->sample ?? "{{ {$handle} }}");
    }

    /**
     * Replace every placeholder in each part of a campaign.
     *
     * @param  CompiledCampaign  $campaign  The campaign.
     * @param  callable(string): string  $value  The value of a handle.
     */
    private static function replace(CompiledCampaign $campaign, callable $value): CompiledCampaign
    {
        $plain = fn (string $text): string => preg_replace_callback(self::PLACEHOLDER, fn (array $match): string => $value($match[1]), $text) ?? $text;
        $html = preg_replace_callback(self::PLACEHOLDER, fn (array $match): string => e($value($match[1])), $campaign->html->html) ?? $campaign->html->html;

        return new CompiledCampaign($plain($campaign->subject), $plain($campaign->preheader), new CompiledEmail($html), $plain($campaign->text));
    }
}
