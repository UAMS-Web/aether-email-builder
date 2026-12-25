<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Tags;

use InvalidArgumentException;
use Statamic\Facades\Site as Sites;
use Statamic\Sites\Site;
use Statamic\Tags\Tags;
use UAMSWeb\Aether\EmailBuilder\Signup\SignupSettings;

/**
 * The `{{ campaigns:... }}` tags.
 */
final class Campaigns extends Tags
{
    /**
     * The tag's handle.
     *
     * @var string
     */
    protected static $handle = 'campaigns';

    /**
     * `{{ campaigns:form lists="news|events" }}`: a subscription form for lists on the signup allow-list.
     *
     * Parameters: `lists`, the list handles, separated by `|` or `,` (required); `name`, whether
     * to ask for a name (default true); `button`, the button's label. The form carries Laravel's
     * form token, which Statamic's static cache replaces on every page it serves, as it does
     * for its own forms, so the form works on a statically cached page.
     *
     * @throws InvalidArgumentException When `lists` is missing or names a list not on the allow-list.
     */
    public function form(): string
    {
        $settings = app(SignupSettings::class);

        $lists = array_values(array_filter(array_map(trim(...), preg_split('/[|,]/', self::text($this->params->get('lists', ''))) ?: [])));
        if ($lists === []) {
            throw new InvalidArgumentException('The {{ campaigns:form }} tag needs `lists`, the signup list handles it subscribes to.');
        }

        foreach ($lists as $handle) {
            if (! $settings->hasList($handle)) {
                throw new InvalidArgumentException("The {{ campaigns:form }} tag names the list '{$handle}', which is not in `aether-email-builder.signup.lists`.");
            }
        }

        $site = Sites::current();
        $handle = $site instanceof Site ? $site->handle() : 'default';

        /** @var view-string $view The add-on's own view, which a host may override but not remove. */
        $view = 'aether-email-builder::tags.form';

        return view($view, [
            'action' => route('statamic.aether-email-builder.signup.submit'),
            'lists' => $lists,
            'labels' => array_map(fn (string $handle): string => $settings->lists[$handle]['label'], $lists),
            'site' => $handle,
            'source' => request()->url(),
            'honeypot' => $settings->honeypot,
            'askName' => $this->params->bool('name', true),
            'button' => self::text($this->params->get('button', 'Subscribe')),
            'id' => 'aeb-signup-'.substr(md5(implode('|', $lists)), 0, 8),
        ])->render();
    }

    /**
     * A tag parameter as text, empty when it is not a scalar.
     */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
