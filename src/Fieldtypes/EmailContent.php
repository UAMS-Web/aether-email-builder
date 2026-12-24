<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Fieldtypes;

use Illuminate\Support\Arr;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Bard;
use UAMSWeb\Aether\EmailBuilder\EmailSets;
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

        // Replace the sets with the registered email sets
        $config = [...Arr::wrap(parent::config()), 'sets' => app(EmailSets::class)->registry()->grouped(BlockRegistry::SET)];

        return $key === null ? $config : ($config[$key] ?? $fallback);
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
