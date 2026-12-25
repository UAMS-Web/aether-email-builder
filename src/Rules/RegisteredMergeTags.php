<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;

/**
 * Refuses an email content value using a merge tag that is not registered.
 *
 * A tag nobody fills renders as empty text, or as the tag itself, in an email that has
 * already gone out. This rule reads every text in the value, in rich text and in each
 * set's fields, nested or not, and fails once for each tag it does not know, naming it
 * and the field.
 */
final readonly class RegisteredMergeTags implements ValidationRule
{
    /**
     * Use the registered merge tags.
     *
     * @param  MergeTagRegistry  $tags  The registered merge tags.
     */
    public function __construct(private MergeTagRegistry $tags) {}

    /**
     * Fail once for each merge tag in the value that is not registered.
     *
     * @param  string  $attribute  The field's handle.
     * @param  mixed  $value  The field's value: Bard nodes, or null when empty.
     * @param  Closure(string, ?string=): mixed  $fail  Records a failure.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Leave an empty value to the field's other rules
        if (! is_array($value)) {
            return;
        }

        // Collect each unregistered tag in any text of the value, once
        $refused = [];
        array_walk_recursive($value, function (mixed $text) use (&$refused): void {
            if (is_string($text)) {
                foreach ($this->tags->unregistered($text) as $tag) {
                    $refused[$tag] = true;
                }
            }
        });

        // Name each, with the field
        foreach (array_keys($refused) as $tag) {
            $fail("The field '{$attribute}' uses the merge tag '{$tag}', which is not registered.");
        }
    }
}
