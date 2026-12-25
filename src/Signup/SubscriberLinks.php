<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Signup;

use JsonException;

/**
 * Builds the signed public links of the signup flow: confirmation, cancellation, the preference center and unsubscribe.
 *
 * Each link carries its data sealed by {@see SignedLinks}, and expires: a confirmation or
 * cancellation link after the configured hours, a preference-center or unsubscribe link after
 * the configured days. A host or a dispatcher that knows a recipient's address builds that
 * recipient's preference-center and unsubscribe links here.
 */
final readonly class SubscriberLinks
{
    /**
     * The links.
     *
     * @param  SignedLinks  $signed  Seals each link's data.
     * @param  SignupSettings  $settings  The signup settings, for each link's lifetime.
     */
    public function __construct(
        private SignedLinks $signed,
        private SignupSettings $settings,
    ) {}

    /**
     * The link that confirms a pending signup.
     *
     * @throws JsonException When the signup cannot be encoded.
     */
    public function confirm(PendingSignup $signup): string
    {
        return $this->url('confirm', SignedLinks::CONFIRM, $signup->toArray(), $this->settings->confirmHours * 3600);
    }

    /**
     * The link that cancels a pending signup, which only says so: nothing was stored to remove.
     *
     * @param  string  $site  The handle of the site whose brand the page carries.
     *
     * @throws JsonException When the data cannot be encoded.
     */
    public function cancel(string $site): string
    {
        return $this->url('cancel', SignedLinks::CANCEL, ['site' => $site], $this->settings->confirmHours * 3600);
    }

    /**
     * The link to an address's preference center.
     *
     * @param  string  $email  The address.
     * @param  string  $site  The handle of the site whose brand the page carries.
     *
     * @throws JsonException When the data cannot be encoded.
     */
    public function preferences(string $email, string $site): string
    {
        return $this->url('preferences', SignedLinks::PREFERENCES, ['email' => $email, 'site' => $site], $this->settings->linkDays * 86400);
    }

    /**
     * The link that unsubscribes an address from lists, and the target of a one-click unsubscribe `POST`.
     *
     * @param  string  $email  The address.
     * @param  string  $site  The handle of the site whose brand the page carries.
     * @param  list<string>  $lists  The list handles to leave.
     *
     * @throws JsonException When the data cannot be encoded.
     */
    public function unsubscribe(string $email, string $site, array $lists): string
    {
        return $this->url('unsubscribe', SignedLinks::UNSUBSCRIBE, ['email' => $email, 'site' => $site, 'lists' => $lists], $this->settings->linkDays * 86400);
    }

    /**
     * Build a link to a route with its sealed token.
     *
     * @param  string  $route  The route, after the add-on's route name prefix.
     * @param  string  $purpose  The purpose the token is sealed for.
     * @param  array<string, mixed>  $data  The data it carries.
     * @param  int  $seconds  How long it works.
     *
     * @throws JsonException When the data cannot be encoded.
     */
    private function url(string $route, string $purpose, array $data, int $seconds): string
    {
        // Built on the application's configured address, never the request's: a link built from
        // a forged `Host` header would put another site's address in a genuine email
        $path = route('statamic.aether-email-builder.signup.'.$route, ['token' => $this->signed->seal($purpose, $data, $seconds)], false);
        $root = config('app.url');

        return (is_string($root) ? rtrim($root, '/') : '').$path;
    }
}
