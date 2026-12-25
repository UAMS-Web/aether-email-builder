<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder;

use InvalidArgumentException;
use Statamic\Facades\Fieldset;
use Statamic\Fields\Fieldset as FieldsetObject;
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
    ];

    /**
     * The registry the email sets are registered in.
     */
    private readonly BlockRegistry $registry;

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
     * The namespaced view that renders a set.
     *
     * @param  string  $handle  The set's handle, such as `email_heading`.
     * @return string The view name, such as `aether-email-builder::email.sets.email_heading`.
     */
    public static function view(string $handle): string
    {
        return self::NAMESPACE.'::email.sets.'.$handle;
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
     * Make the image set pick from an asset container instead of taking an image URL.
     *
     * The set's fields come from its fieldset, which Statamic finds once a request and keeps,
     * so the fieldset it keeps is given an asset field naming the container in place of the
     * URL field. With no container the URL field stays: an asset field naming none fails to
     * load on a host with more than one container, and with it the whole email content field.
     *
     * @param  mixed  $container  The configured container handle; null or empty for the URL field.
     *
     * @throws InvalidArgumentException When the configured value is not a container handle.
     */
    public function useImageContainer(mixed $container): void
    {
        if ($container === null || $container === '') {
            return;
        }

        if (! is_string($container) || preg_match('/\A[a-z0-9_-]+\z/i', $container) !== 1) {
            throw new InvalidArgumentException('The `aether-email-builder.email_blocks.image_container` config is not an asset container handle.');
        }

        $fieldset = Fieldset::find(self::fieldset('email_image'));
        if (! $fieldset instanceof FieldsetObject) {
            throw new InvalidArgumentException("The fieldset '".self::fieldset('email_image')."' does not exist.");
        }

        $fieldset->setContents([...$fieldset->contents(), 'fields' => [
            ['handle' => self::IMAGE_ASSET, 'field' => ['type' => 'assets', 'display' => 'Image', 'instructions' => 'An image from the email images container.', 'container' => $container, 'max_files' => 1, 'mode' => 'list', 'validate' => ['required']]],
            ['handle' => 'alt', 'field' => ['type' => 'text', 'display' => 'Alternative text', 'instructions' => 'What the image shows, for readers who cannot see it.', 'validate' => ['required']]],
        ]]);
    }

    /**
     * The registry the email sets are registered in.
     */
    public function registry(): BlockRegistry
    {
        return $this->registry;
    }
}
