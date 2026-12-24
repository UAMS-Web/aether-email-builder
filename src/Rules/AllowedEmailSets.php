<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses an email content value holding a set its template does not allow.
 *
 * The email content field offers only its `allowed_sets` in the editor, but Bard
 * keeps a saved set of any type, so a crafted save could store another. This rule
 * reads every set node in the value and fails, naming the set, on a type outside
 * the list. Text nodes are not sets and are left alone.
 */
final readonly class AllowedEmailSets implements ValidationRule
{
    /**
     * Use the set handles the field allows.
     *
     * @param  list<string>  $allowed  The set handles the field allows.
     */
    public function __construct(private array $allowed) {}

    /**
     * Fail once for each set type the field does not allow.
     *
     * @param  string  $attribute  The field's handle.
     * @param  mixed  $value  The field's value: a list of Bard nodes, or null when empty.
     * @param  Closure(string, ?string=): mixed  $fail  Records a failure.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Leave an empty value to the field's other rules
        if (! is_array($value)) {
            return;
        }

        // Collect the set types the field does not allow, each once
        $refused = [];
        foreach ($value as $node) {
            if (! is_array($node) || ($node['type'] ?? null) !== 'set') {
                continue;
            }

            $type = is_array($node['attrs'] ?? null) && is_array($node['attrs']['values'] ?? null)
                ? ($node['attrs']['values']['type'] ?? null)
                : null;
            $name = is_string($type) ? $type : '(no type)';

            if (! in_array($name, $this->allowed, true)) {
                $refused[$name] = true;
            }
        }

        // Name each refused set
        foreach (array_keys($refused) as $name) {
            $fail("The set '{$name}' is not one this template allows.");
        }
    }
}
