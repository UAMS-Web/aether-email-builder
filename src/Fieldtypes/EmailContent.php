<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Fieldtypes;

use Illuminate\Support\Arr;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Bard;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSource;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
use UAMSWeb\Aether\EmailBuilder\EmailSets;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;
use UAMSWeb\Aether\EmailBuilder\Rules\AllowedEmailSets;
use UAMSWeb\Aether\EmailBuilder\Rules\RegisteredMergeTags;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;

/**
 * A Bard field whose sets are the email sets.
 *
 * It reads the add-on's own registry ({@see EmailSets}), not the page builder's
 * shared one, so it offers the email sets and no page set, and a page builder
 * field offers no email set. Statamic registers it from `src/Fieldtypes`.
 */
class EmailContent extends Bard
{
    /**
     * The fieldtype's handle in a blueprint.
     *
     * @var string
     */
    protected static $handle = 'aether_email_content';

    /**
     * The fieldtype's name in the Control Panel.
     *
     * @var string
     */
    protected static $title = 'Email Content';

    /**
     * The Control Panel component that edits it: Statamic's own Bard.
     *
     * @var string
     */
    protected $component = 'bard';

    /**
     * The field's config, with `sets` filled from the email registry.
     *
     * @param  string|null  $key  One config key to read, or null for the whole config.
     * @param  mixed  $fallback  The value for a key the config does not hold.
     * @return mixed The whole config, or the key's value.
     */
    #[\Override]
    public function config(?string $key = null, $fallback = null)
    {
        // Read the plain config when no field is attached, as Statamic does while listing fieldtypes
        if ($this->field === null) {
            return parent::config($key, $fallback);
        }

        // Replace the sets with the registered email sets, narrowed to the field's allowed list
        $config = Arr::wrap(parent::config());
        $sets = app(EmailSets::class);
        $groups = self::withImageFields($sets->registry()->grouped(BlockRegistry::SET), $sets->imageFields());
        $config['sets'] = self::allowedOnly(self::withContentSources($groups, app(ContentSources::class)), $config['allowed_sets'] ?? null);

        return $key === null ? $config : ($config[$key] ?? $fallback);
    }

    /**
     * The field's rules, with the refusal of a saved set its `allowed_sets` list leaves out, and
     * of a merge tag that is not registered.
     *
     * @return array<mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        // Refuse a set outside the field's list, when it names one
        $allowed = $this->field === null ? null : $this->config('allowed_sets');
        if (is_array($allowed)) {
            $rules[] = new AllowedEmailSets(array_values(array_filter($allowed, is_string(...))));
        }

        // Refuse a merge tag that is not registered, in any text of the value
        $rules[] = new RegisteredMergeTags(app(MergeTagRegistry::class));

        return $rules;
    }

    /**
     * Give the image set the fields that pick from the configured container, when there are any.
     *
     * @param  array<string, array<string, mixed>>  $groups  The grouped sets config.
     * @param  ?list<array{handle: string, field: array<mixed>}>  $fields  The image set's fields, or null to keep it as registered.
     * @return array<string, array<string, mixed>> The groups, with the image set's fields replaced.
     */
    private static function withImageFields(array $groups, ?array $fields): array
    {
        if ($fields === null) {
            return $groups;
        }

        foreach ($groups as $handle => $group) {
            $sets = $group['sets'] ?? null;
            if (is_array($sets) && is_array($sets['email_image'] ?? null)) {
                $sets['email_image'] = [...$sets['email_image'], 'fields' => $fields];
                $groups[$handle] = [...$group, 'sets' => $sets];
            }
        }

        return $groups;
    }

    /**
     * Give each content set its source's fields before its own, and drop one with no source.
     *
     * @param  array<string, array<string, mixed>>  $groups  The grouped sets config.
     * @param  ContentSources  $sources  The content sources.
     * @return array<string, array<string, mixed>> The groups, and only those that still hold a set.
     */
    private static function withContentSources(array $groups, ContentSources $sources): array
    {
        $result = [];
        foreach ($groups as $handle => $group) {
            $sets = is_array($group['sets'] ?? null) ? $group['sets'] : [];
            foreach (ContentSources::SETS as $set) {
                if (! is_array($sets[$set] ?? null)) {
                    continue;
                }

                $source = $sources->find($set);
                if (! $source instanceof ContentSource) {
                    unset($sets[$set]);

                    continue;
                }

                $sets[$set]['fields'] = [...$source->fields(), ...app(EmailSets::class)->fields($set)];
            }

            if ($sets !== []) {
                $result[$handle] = [...$group, 'sets' => $sets];
            }
        }

        return $result;
    }

    /**
     * Keep only the sets a field allows, and the groups that still hold one.
     *
     * A template's blueprint names its allowed sets in the field's `allowed_sets`
     * option, so the editor offers only those, and {@see rules()} refuses a save
     * holding any other. Content saved some other way is not checked, so whatever
     * reads a campaign's content must still not assume every set in it is allowed.
     * A field with no list, or a list that is not an array, offers every email set.
     *
     * @param  array<string, array<string, mixed>>  $groups  The grouped sets config.
     * @param  mixed  $allowed  The field's `allowed_sets` option.
     * @return array<string, array<string, mixed>> The groups narrowed to the allowed sets.
     */
    private static function allowedOnly(array $groups, mixed $allowed): array
    {
        // Offer everything when the field names no list
        if (! is_array($allowed)) {
            return $groups;
        }

        $narrowed = [];
        foreach ($groups as $handle => $group) {
            // Keep the group's sets the list names
            $sets = is_array($group['sets'] ?? null) ? $group['sets'] : [];
            $kept = array_filter($sets, fn (mixed $set, int|string $setHandle): bool => in_array($setHandle, $allowed, true), ARRAY_FILTER_USE_BOTH);

            // Drop a group with no set left
            if ($kept !== []) {
                $narrowed[$handle] = [...$group, 'sets' => $kept];
            }
        }

        return $narrowed;
    }

    /**
     * The Control Panel meta, with each set's new values and defaults always included.
     *
     * Bard leaves `new` and `defaults` out when the field's parent has a saved
     * blueprint, as an entry has, and the editor then asks Statamic's replicator
     * set endpoint for a set as it is added. That endpoint reads the sets written
     * in the blueprint file, which holds none for this field, so adding a set
     * would fail. Sending both here means the editor never asks the endpoint.
     * They are built from a copy of the field with no parent; the email sets'
     * fields read nothing from the parent, so their new values are the same.
     *
     * @return mixed The meta Bard preloads, with `new` and `defaults` filled.
     */
    #[\Override]
    public function preload()
    {
        // Let Bard build the meta, and keep it as it is when Bard included the sets
        $meta = parent::preload();
        $field = $this->field();
        if (! is_array($meta) || $meta['new'] !== null || ! $field instanceof Field) {
            return $meta;
        }

        // Preload a copy of the field with no parent, for which Bard always includes the sets
        $detached = clone $field;
        $detached->setParent(null);

        $copy = $detached->fieldtype();
        $unsaved = $copy instanceof self ? $copy->preload() : null;
        if (! is_array($unsaved)) {
            return $meta;
        }

        return [...$meta, 'new' => $unsaved['new'] ?? null, 'defaults' => $unsaved['defaults'] ?? null];
    }
}
