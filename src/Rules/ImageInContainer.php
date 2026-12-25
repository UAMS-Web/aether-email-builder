<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Statamic\Assets\Asset as AssetObject;
use Statamic\Facades\Asset;
use UAMSWeb\Aether\EmailBuilder\EmailSets;

/**
 * Refuse an email image that is not an asset in the configured image container.
 *
 * The asset field offers only that container, but a save from outside the Control
 * Panel, or one made before the setting changed, can carry an asset from another
 * container or one since deleted. The field submits asset ids, `container::path`.
 */
final readonly class ImageInContainer implements ValidationRule
{
    /**
     * {@inheritDoc}
     *
     * @param  string  $attribute  The field being validated.
     * @param  mixed  $value  The submitted asset ids.
     * @param  Closure(string): mixed  $fail  Records a failure.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Leave an empty field to the required rule, and the field to the URL field without a container
        $container = app(EmailSets::class)->imageContainer();
        $ids = array_values(array_filter(is_array($value) ? $value : [$value], fn (mixed $id): bool => $id !== null && $id !== ''));
        if ($container === null || $ids === []) {
            return;
        }

        // Refuse each id outside the container, or naming no asset in it
        foreach ($ids as $id) {
            $shown = is_scalar($id) ? (string) $id : get_debug_type($id);
            if (! is_string($id) || ! str_starts_with($id, "{$container}::") || ! Asset::find($id) instanceof AssetObject) {
                $fail("The image '{$shown}' is not in the email images container '{$container}'. Pick an image from that container.");
            }
        }
    }
}
