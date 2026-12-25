<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;

/**
 * Refuses a value using a merge tag that is not registered, or one in a link.
 *
 * A tag nobody fills renders as the tag itself in an email that has already gone out. This
 * rule reads a text field's value, or every text in an email content value: each string,
 * and the joined text of each run of rich-text nodes, so a tag split by a mark (part of it
 * bold) is read as the compiler reads it. It fails once for each tag it does not know, and
 * for any tag in a link's address, where a recipient's value would change the link.
 * A blueprint names it as `new \UAMSWeb\Aether\EmailBuilder\Rules\RegisteredMergeTags`.
 */
final readonly class RegisteredMergeTags implements ValidationRule
{
    /**
     * The registered merge tags.
     */
    private MergeTagRegistry $tags;

    /**
     * Use the registered merge tags, the application's own when none are given.
     *
     * @param  MergeTagRegistry|null  $tags  The registered merge tags.
     */
    public function __construct(?MergeTagRegistry $tags = null)
    {
        $this->tags = $tags ?? app(MergeTagRegistry::class);
    }

    /**
     * Fail once for each unregistered merge tag in the value, and once for a tag in a link.
     *
     * @param  string  $attribute  The field's handle.
     * @param  mixed  $value  A text field's text, or an email content field's Bard nodes; null when empty.
     * @param  Closure(string, ?string=): mixed  $fail  Records a failure.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $texts = [];
        $links = false;
        if (is_string($value)) {
            $texts[] = $value;
        } elseif (is_array($value)) {
            $links = $this->collect($value, $texts);
        }

        // Name each unregistered tag once, with the field
        $refused = [];
        foreach ($texts as $text) {
            foreach ($this->tags->unregistered($text) as $tag) {
                $refused[$tag] = true;
            }
        }

        foreach (array_keys($refused) as $tag) {
            $fail("The field '{$attribute}' uses the merge tag '{$tag}', which is not registered.");
        }

        if ($links) {
            $fail("The field '{$attribute}' has a merge tag in a link's address. A recipient's value would change the link, so write the tag in the link's text instead.");
        }
    }

    /**
     * Collect every string in a value, and the joined text of each node's rich-text children.
     *
     * @param  array<mixed>  $value  The value.
     * @param  list<string>  $texts  The texts found so far.
     * @return bool Whether a link's address holds a merge tag.
     */
    private function collect(array $value, array &$texts): bool
    {
        $links = false;
        $joined = '';
        foreach ($value as $key => $item) {
            if (is_string($item)) {
                $texts[] = $item;
                $links = $links || (in_array($key, ['href', 'url'], true) && $this->tags->mentions($item));
            } elseif (is_array($item)) {
                $links = $this->collect($item, $texts) || $links;
                if (($item['type'] ?? null) === 'text' && is_string($item['text'] ?? null)) {
                    $joined .= $item['text'];
                }
            }
        }

        if ($joined !== '') {
            $texts[] = $joined;
        }

        return $links;
    }
}
