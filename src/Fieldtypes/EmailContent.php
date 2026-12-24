<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Fieldtypes;

use Illuminate\Support\Arr;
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
}
