<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;

/**
 * Require an email image's alternative text unless the image is marked decorative.
 *
 * It reads the `decorative` toggle beside the field, in the same set, and runs on an
 * empty value, which an ordinary rule would skip.
 */
final class AltTextOrDecorative implements DataAwareRule, ValidationRule
{
    /**
     * Run the rule on an empty value too.
     */
    public bool $implicit = true;

    /**
     * The data being validated.
     *
     * @var array<mixed>
     */
    private array $data = [];

    /**
     * {@inheritDoc}
     *
     * @param  array<mixed>  $data  The data being validated.
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * {@inheritDoc}
     *
     * @param  string  $attribute  The field being validated, as a dotted path.
     * @param  mixed  $value  The alternative text.
     * @param  Closure(string): mixed  $fail  Records a failure.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Read the toggle beside the field
        $parent = str_contains($attribute, '.') ? substr($attribute, 0, (int) strrpos($attribute, '.') + 1) : '';
        if (Arr::get($this->data, $parent.'decorative') === true) {
            return;
        }

        if (! is_string($value) || trim($value) === '') {
            $fail('Write the alternative text, or mark the image decorative if it adds nothing a reader needs.');
        }
    }
}
