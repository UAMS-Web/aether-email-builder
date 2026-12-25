<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Tags;

use InvalidArgumentException;
use Statamic\Facades\Site as Sites;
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

        $lists = array_values(array_filter(array_map(trim(...), preg_split('/[|,]/', (string) $this->params->get('lists', '')) ?: [])));
        if ($lists === []) {
            throw new InvalidArgumentException('The {{ campaigns:form }} tag needs `lists`, the signup list handles it subscribes to.');
        }

        foreach ($lists as $handle) {
            if (! $settings->hasList($handle)) {
                throw new InvalidArgumentException("The {{ campaigns:form }} tag names the list '{$handle}', which is not in `aether-email-builder.signup.lists`.");
            }
        }

        $site = Sites::current();

        return view('aether-email-builder::tags.form', [
            'action' => route('aether-email-builder.signup.submit'),
            'lists' => $lists,
            'labels' => array_map(fn (string $handle): string => $settings->lists[$handle]['label'], $lists),
            'site' => $site->handle(),
            'source' => request()->url(),
            'honeypot' => $settings->honeypot,
            'askName' => $this->params->bool('name', true),
            'button' => (string) $this->params->get('button', 'Subscribe'),
            'id' => 'aeb-signup-'.substr(md5(implode('|', $lists)), 0, 8),
        ])->render();
    }
}
