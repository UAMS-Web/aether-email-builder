<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder;

use Illuminate\Support\Facades\Log;
use Statamic\Contracts\Assets\AssetContainer as AssetContainerContract;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Fieldset;
use Statamic\Fields\Field;
use Statamic\Fields\Fieldset as FieldsetObject;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
use UAMSWeb\Aether\EmailBuilder\Rules\ImageInContainer;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;

/**
 * The email sets, registered in a block registry of their own.
 *
 * The page builder's fieldtypes read the one {@see BlockRegistry} the container
 * shares, and the registry has no notion of where a set may be used. Registering
 * an email set there would offer it in every page's article field. This class
 * keeps its own registry instance instead, and the email content fieldtype reads
 * it, so an email set is offered inside email content and never in page content.
 *
 * The handles carry an `email_` prefix. The registry also applies the page
 * builder's `aether-page-builder.sets.disabled` list, and the prefix keeps a
 * handle a host turns off there, such as `image`, from turning off an email set.
 */
final class EmailSets
{
    /**
     * The fieldset and view namespace of the add-on.
     */
    public const string NAMESPACE = 'aether-email-builder';

    /**
     * The image set's asset field, used in place of its URL field when a container is configured.
     */
    public const string IMAGE_ASSET = 'asset';

    /**
     * The email sets by handle, with how each is listed in the picker.
     *
     * @var array<string, array{display: string, instructions: string, icon: string, group: string, order: int}>
     */
    public const array SETS = [
        'email_heading' => ['display' => 'Heading', 'instructions' => 'A heading line.', 'icon' => 'text-formatting-initial-letter', 'group' => 'text', 'order' => 10],
        'email_text' => ['display' => 'Text', 'instructions' => 'A paragraph of text.', 'icon' => 'text-formatting-initial-letter', 'group' => 'text', 'order' => 20],
        'email_button' => ['display' => 'Button', 'instructions' => 'A link styled as a button.', 'icon' => 'programming-script-code', 'group' => 'interactive', 'order' => 10],
        'email_image' => ['display' => 'Image', 'instructions' => 'An image with alternative text.', 'icon' => 'media-image-camera', 'group' => 'image_video', 'order' => 10],
        'email_divider' => ['display' => 'Divider', 'instructions' => 'A horizontal rule between sections.', 'icon' => 'layout-grid-dots', 'group' => 'layout', 'order' => 10],
        'email_spacer' => ['display' => 'Spacer', 'instructions' => 'Vertical space between sections.', 'icon' => 'layout-grid-dots', 'group' => 'layout', 'order' => 20],
        'email_news' => ['display' => 'News', 'instructions' => 'News posts from this site.', 'icon' => 'content-book-open', 'group' => 'content', 'order' => 10],
        'email_people' => ['display' => 'People', 'instructions' => 'People from the directory.', 'icon' => 'content-book-open', 'group' => 'content', 'order' => 20],
        'email_events' => ['display' => 'Events', 'instructions' => 'Upcoming events.', 'icon' => 'content-book-open', 'group' => 'content', 'order' => 30],
    ];

    /**
     * The registry the email sets are registered in.
     */
    private readonly BlockRegistry $registry;

    /**
     * The image container settings already logged as naming no container, keyed by the value shown.
     *
     * @var array<string, true>
     */
    private array $warned = [];

    /**
     * Start with an empty registry, separate from the page builder's shared one.
     *
     * It is built here and never taken as a parameter: the container fills a
     * typed constructor parameter from its own binding even when the parameter
     * has a default, which would hand this class the shared registry.
     */
    public function __construct()
    {
        $this->registry = new BlockRegistry;
    }

    /**
     * The namespaced fieldset that defines a set's fields.
     *
     * @param  string  $handle  The set's handle, such as `email_heading`.
     * @return string The fieldset handle, such as `aether-email-builder::email_heading`.
     */
    public static function fieldset(string $handle): string
    {
        return self::NAMESPACE.'::'.$handle;
    }

    /**
     * The namespaced view that renders a set; the content sets share one.
     *
     * @param  string  $handle  The set's handle, such as `email_heading`.
     * @return string The view name, such as `aether-email-builder::email.sets.email_heading`.
     */
    public static function view(string $handle): string
    {
        return in_array($handle, ContentSources::SETS, true) ? self::NAMESPACE.'::email.content' : self::NAMESPACE.'::email.sets.'.$handle;
    }

    /**
     * Register every email set the disabled list leaves on.
     *
     * @param  mixed  $disabled  The configured handles to turn off. Anything other than an array turns nothing off, and a non-string entry matches no handle, because the lookup is strict.
     */
    public function register(mixed $disabled): void
    {
        // Read the list, or nothing when the config holds something else
        $off = is_array($disabled) ? $disabled : [];

        foreach (self::SETS as $handle => $options) {
            // Skip a set the config turned off
            if (in_array($handle, $off, true)) {
                continue;
            }

            $this->registry->registerSet($handle, self::fieldset($handle), $options);
        }
    }

    /**
     * The configured image container's handle, when it names a container that exists.
     *
     * Anything else keeps the image URL field: an asset field naming a missing container, or
     * none on a host with several, fails to load, and with it the whole email content field. A
     * value that names no container is logged once, naming it, rather than stopping the site.
     *
     * @return ?string The container's handle, or null for the image URL field.
     */
    public function imageContainer(): ?string
    {
        // Read the setting; null or empty means the URL field
        $configured = config('aether-email-builder.email_blocks.image_container');
        if ($configured === null || $configured === '') {
            return null;
        }

        // Use a handle that names an existing container
        if (is_string($configured) && preg_match('/\A[a-z0-9_-]+\z/i', $configured) === 1 && AssetContainer::find($configured) instanceof AssetContainerContract) {
            return $configured;
        }

        // Log anything else once, and keep the URL field
        $shown = is_scalar($configured) ? (string) $configured : get_debug_type($configured);
        if (! isset($this->warned[$shown])) {
            $this->warned[$shown] = true;
            Log::warning("The `aether-email-builder.email_blocks.image_container` config, '{$shown}', names no asset container, so the email image set keeps its image URL field. Name an existing container's handle, or set it to null.");
        }

        return null;
    }

    /**
     * The image set's fields with its URL field replaced by an asset field on the configured container.
     *
     * The fields are built each time the email content field reads its sets, from the set's
     * fieldset as Statamic finds it, so a host's own version of the fieldset keeps its other
     * fields, and nothing is written back to the fieldset: saving it in the Control Panel saves
     * the URL field. Every image then needs an asset in the container: an image saved with a
     * URL before the container was named is picked again before the campaign saves.
     *
     * @return ?list<array{handle: string, field: array<mixed>}> The fields, or null to keep the set as registered.
     */
    public function imageFields(): ?array
    {
        // Keep the set as registered without a usable container
        $container = $this->imageContainer();
        $fieldset = $container === null ? null : Fieldset::find(self::fieldset('email_image'));
        if (! $fieldset instanceof FieldsetObject) {
            return null;
        }

        // Copy the set's fields, putting the asset field where the URL field was
        $asset = ['handle' => self::IMAGE_ASSET, 'field' => ['type' => 'assets', 'display' => 'Image', 'instructions' => 'An image from the email images container.', 'container' => $container, 'max_files' => 1, 'mode' => 'list', 'validate' => ['bail', 'required', 'new \\'.ImageInContainer::class, 'mimes:jpg,jpeg,png,gif']]];
        $fields = [];
        foreach ($fieldset->fields()->all() as $handle => $field) {
            if ($field instanceof Field) {
                $fields[] = $handle === 'url' ? $asset : ['handle' => (string) $handle, 'field' => $field->config()];
            }
        }

        // Add the asset field first when the host's fieldset has no URL field to replace
        return in_array($asset, $fields, true) ? $fields : [$asset, ...$fields];
    }

    /**
     * A set's own fields, from its fieldset as Statamic finds it, in the form a set's config holds them.
     *
     * @param  string  $handle  The set's handle.
     * @return list<array{handle: string, field: array<mixed>}>
     */
    public function fields(string $handle): array
    {
        $fieldset = Fieldset::find(self::fieldset($handle));
        $fields = [];
        foreach ($fieldset instanceof FieldsetObject ? $fieldset->fields()->all() : [] as $name => $field) {
            if ($field instanceof Field) {
                $fields[] = ['handle' => (string) $name, 'field' => $field->config()];
            }
        }

        return $fields;
    }

    /**
     * The registry the email sets are registered in.
     */
    public function registry(): BlockRegistry
    {
        return $this->registry;
    }
}
