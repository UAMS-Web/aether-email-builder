<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SiteUnsubscribeLinks;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Signup\InvalidLink;
use UAMSWeb\Aether\EmailBuilder\Signup\PublicBrand;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyClient;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyException;
use UAMSWeb\Aether\EmailBuilder\Signup\SignedLinks;
use UAMSWeb\Aether\EmailBuilder\Signup\SignupSettings;
use UAMSWeb\Aether\EmailBuilder\Signup\SubscriberLinks;

/**
 * The preference center and the unsubscribe landings, reached by signed links that carry the address.
 *
 * An unsubscribe link answers a `POST` by unsubscribing at once, with no login, no
 * confirmation and no form token, which is what a mail client's one-click unsubscribe
 * (RFC 8058) sends. Opening it shows a page whose button sends the same `POST`.
 */
final class SubscriberController extends PublicPageController
{
    /**
     * The controller.
     *
     * @param  PublicBrand  $brands  Resolves the sending site's brand.
     * @param  SignupSettings  $settings  The signup settings.
     * @param  SignedLinks  $signed  Opens the signed links.
     * @param  SubscriberLinks  $links  Builds the signed links.
     * @param  CampaignLists  $registry  The list registry, which a one-off send's link names.
     */
    public function __construct(
        PublicBrand $brands,
        private readonly SignupSettings $settings,
        private readonly SignedLinks $signed,
        private readonly SubscriberLinks $links,
        private readonly CampaignLists $registry,
    ) {
        parent::__construct($brands);
    }

    /**
     * Show the preference center: every allowed list, with the address's status on each.
     */
    public function preferences(Request $request, SendyClient $sendy): Response
    {
        $subscriber = $this->subscriber(SignedLinks::PREFERENCES, $request->query('token'));
        if ($subscriber instanceof Response) {
            return $subscriber;
        }

        return $this->preferencesPage($sendy, $subscriber, $request->string('token')->value());
    }

    /**
     * Save the preference center: join the lists ticked, and leave the lists unticked.
     *
     * Joining a list from here is a fresh consent, recorded with this page as its source. A
     * list Sendy refuses the address on is named on the page and the other changes still apply:
     * the refusal is the address's own state, which no retry changes, so nothing is logged.
     */
    public function update(Request $request, SendyClient $sendy): Response
    {
        $token = $request->input('token');
        $subscriber = $this->subscriber(SignedLinks::PREFERENCES, $token);
        if ($subscriber instanceof Response) {
            return $subscriber;
        }

        $wanted = array_filter((array) $request->input('lists', []), is_string(...));
        $now = Carbon::now()->toIso8601String();

        // Apply each list's change, noting a list Sendy refuses the address on and going on to the next
        $refused = [];
        try {
            foreach ($this->settings->lists as $handle => $list) {
                $status = $sendy->status($subscriber['email'], $list['id']);
                if (in_array($status, SendyClient::BLOCKED_STATUSES, true)) {
                    continue;
                }

                $joins = in_array($handle, $wanted, true);
                if ($joins && $status !== 'Subscribed') {
                    try {
                        $sendy->subscribe($subscriber['email'], $list['id'], '', $this->settings->consentRecord(['submitted_at' => $now, 'confirmed_at' => $now, 'site' => $subscriber['site'], 'lists' => $list['id']]), (string) $request->ip(), url()->to('/'));
                    } catch (SendyException $sendyException) {
                        if (! $sendyException->permanent) {
                            throw $sendyException;
                        }

                        $refused[] = $list['label'];
                    }
                } elseif (! $joins && $status === 'Subscribed') {
                    $sendy->unsubscribe($subscriber['email'], $list['id']);
                }
            }
        } catch (SendyException $sendyException) {
            return $this->sendyFailed($subscriber['site'], $sendyException);
        }

        return $this->preferencesPage($sendy, $subscriber, is_string($token) ? $token : '', [
            'Your subscriptions are saved.',
            ...($refused === [] ? [] : ['This address cannot join '.implode(', ', $refused).': mail to it has bounced, been marked as spam, or been suppressed. Contact us if you think this is a mistake.']),
        ]);
    }

    /**
     * Show the unsubscribe page of an unsubscribe link, whose button unsubscribes.
     */
    public function unsubscribePage(Request $request): Response
    {
        $subscriber = $this->subscriber(SignedLinks::UNSUBSCRIBE, $request->query('token'));
        if ($subscriber instanceof Response) {
            return $subscriber;
        }

        return $this->page('unsubscribe', $subscriber['site'], [
            'action' => $request->fullUrl(),
            'lists' => array_column($this->targets($subscriber['site'], $subscriber['lists']), 'label'),
        ]);
    }

    /**
     * Unsubscribe the link's address from the link's lists, at once.
     *
     * This is the one-click unsubscribe target: it needs nothing but the signed link.
     */
    public function unsubscribe(Request $request, SendyClient $sendy, SendStore $store): Response
    {
        $subscriber = $this->subscriber(SignedLinks::UNSUBSCRIBE, $request->query('token'));
        if ($subscriber instanceof Response) {
            return $subscriber;
        }

        // A list the link names that is no longer configured cannot be left, so say so rather
        // than report an unsubscribe that did not happen
        $targets = $this->targets($subscriber['site'], $subscriber['lists']);
        $oneOff = in_array(SiteUnsubscribeLinks::SITE_LISTS, $subscriber['lists'], true);
        $unknown = array_values(array_diff($subscriber['lists'], [...array_keys($targets), SiteUnsubscribeLinks::SITE_LISTS]));
        if ($unknown !== []) {
            Log::error('An unsubscribe link names lists the site no longer has.', ['site' => $subscriber['site'], 'lists' => $unknown]);

            return $this->message($subscriber['site'], 'We could not unsubscribe you', ['This link names a list we no longer have. Reply to any of our emails and we will remove you by hand.'], 409);
        }

        // A one-off send's recipient is usually on none of the lists, so their opt-out is kept
        // here, by the address's hash, before the lists are left
        if ($oneOff) {
            try {
                $store->optOut($subscriber['site'], $subscriber['email']);
            } catch (RuntimeException $runtimeException) {
                Log::error('A one-off opt-out could not be recorded.', ['site' => $subscriber['site'], 'message' => $runtimeException->getMessage()]);

                return $this->message($subscriber['site'], 'We could not make that change', ['Something went wrong on our side. Try again later.'], 500);
            }
        }

        try {
            foreach ($targets as $target) {
                $sendy->unsubscribe($subscriber['email'], $target['id']);
            }
        } catch (SendyException $sendyException) {
            return $this->sendyFailed($subscriber['site'], $sendyException);
        }

        $labels = array_column($targets, 'label');
        $lines = $oneOff ? ['We will not email you directly again.'] : [];
        if ($labels !== [] || ! $oneOff) {
            $lines[] = $labels === [] ? 'You will not receive these emails again.' : 'You will not receive '.implode(', ', $labels).' again.';
        }

        return $this->message($subscriber['site'], 'You are unsubscribed', $lines, 200, [
            'url' => $this->links->preferences($subscriber['email'], $subscriber['site']),
            'label' => 'Manage your other subscriptions',
        ]);
    }

    /**
     * Open a link's token as a subscriber, or the page refusing it.
     *
     * @param  string  $purpose  The purpose the token must be sealed for.
     * @param  mixed  $token  The token.
     * @return array{email: string, site: string, lists: list<string>}|Response
     */
    private function subscriber(string $purpose, mixed $token): array|Response
    {
        if (! $this->settings->isConfigured()) {
            return $this->message(null, 'Subscriptions are not available', ['We cannot change subscriptions right now. Try again later.'], 503);
        }

        try {
            $data = $this->signed->open($purpose, $token);
        } catch (InvalidLink $invalidLink) {
            return $this->refused($invalidLink);
        }

        $lists = $data['lists'] ?? [];
        if (! is_string($data['email'] ?? null) || ! is_string($data['site'] ?? null) || ! is_array($lists)) {
            return $this->refused(InvalidLink::tampered());
        }

        return ['email' => $data['email'], 'site' => $data['site'], 'lists' => array_values(array_filter($lists, is_string(...)))];
    }

    /**
     * Render the preference center with the address's current status on each list.
     *
     * @param  array{email: string, site: string, lists: list<string>}  $subscriber  The subscriber.
     * @param  list<string>  $notices  The paragraphs reporting what the save did, if any.
     */
    private function preferencesPage(SendyClient $sendy, array $subscriber, string $token, array $notices = []): Response
    {
        $lists = [];
        try {
            foreach ($this->settings->lists as $handle => $list) {
                $status = $sendy->status($subscriber['email'], $list['id']);
                $lists[] = ['handle' => $handle, 'label' => $list['label'], 'subscribed' => $status === 'Subscribed', 'blocked' => in_array($status, SendyClient::BLOCKED_STATUSES, true)];
            }
        } catch (SendyException $sendyException) {
            return $this->sendyFailed($subscriber['site'], $sendyException);
        }

        return $this->page('preferences', $subscriber['site'], ['token' => $token, 'lists' => $lists, 'notices' => $notices]);
    }

    /**
     * The lists a link names that can still be left, with Sendy's identifier and label, by the name the link gives.
     *
     * A link names a list in the signup settings by its handle, or, as a one-off send's link
     * does, every registered list of its site with a Sendy list ID, as they are now. A name that
     * resolves to no list is left out.
     *
     * @param  string  $site  The link's site.
     * @param  list<string>  $lists  The lists the link names.
     * @return array<string, array{id: string, label: string}>
     */
    private function targets(string $site, array $lists): array
    {
        $targets = [];
        foreach ($lists as $name) {
            if ($this->settings->hasList($name)) {
                $targets[$name] = ['id' => $this->settings->lists[$name]['id'], 'label' => $this->settings->lists[$name]['label']];
            } elseif ($name === SiteUnsubscribeLinks::SITE_LISTS) {
                foreach ($this->registry->inSite($site) as $list) {
                    if ($list->sendyListId !== '') {
                        $targets[$name.'#'.$list->id] = ['id' => $list->sendyListId, 'label' => $list->title];
                    }
                }
            }
        }

        return $targets;
    }

    /**
     * Log a Sendy failure, without the address, and render the page saying so.
     */
    private function sendyFailed(string $site, SendyException $exception): Response
    {
        Log::error('A subscription change could not be made in Sendy.', ['site' => $site, 'message' => $exception->getMessage()]);

        return $this->message($site, 'We could not make that change', ['Something went wrong on our side. Try again later.'], 502);
    }
}
