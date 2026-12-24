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
 * reads every set node in the value, including one nested in another node's
 * `content`, and fails, naming the set, on a type outside the list.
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

        // Name each set type the field does not allow, once
        foreach (array_keys($this->refused($value, [])) as $name) {
            $fail("The set '{$name}' is not one this template allows.");
        }
    }

    /**
     * Collect the refused set types in a list of nodes and the nodes nested in their content.
     *
     * @param  array<mixed>  $nodes  The nodes.
     * @param  array<string, true>  $refused  The refused types found so far.
     * @return array<string, true> The refused types, in the order first found.
     */
    private function refused(array $nodes, array $refused): array
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            // Check a set node's type
            if (($node['type'] ?? null) === 'set') {
                $type = is_array($node['attrs'] ?? null) && is_array($node['attrs']['values'] ?? null)
                    ? ($node['attrs']['values']['type'] ?? null)
                    : null;
                $name = is_string($type) ? $type : '(no type)';

                if (! in_array($name, $this->allowed, true)) {
                    $refused[$name] = true;
                }
            }

            // Look inside the node's content
            if (is_array($node['content'] ?? null)) {
                $refused = $this->refused($node['content'], $refused);
            }
        }

        return $refused;
    }
}
