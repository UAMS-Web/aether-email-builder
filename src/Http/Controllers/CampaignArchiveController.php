<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use Statamic\Facades\Site as Sites;
use Statamic\Sites\Site;
use Statamic\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UAMSWeb\Aether\EmailBuilder\Archive\ArchivedEmail;
use UAMSWeb\Aether\EmailBuilder\Archive\ArchivedSend;
use UAMSWeb\Aether\EmailBuilder\Archive\ArchivePages;
use UAMSWeb\Aether\EmailBuilder\Compiler\SiteLanguage;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * Serves a sent campaign's public archive page, from the send as it was frozen.
 */
final class CampaignArchiveController
{
    /**
     * The page of one campaign.
     *
     * It is not found for a campaign that was never sent, whose send is not out yet, that has been deleted, or that was sent from another site than the one asked.
     *
     * @param  Request  $request  The request.
     * @param  SendStore  $store  Where the sends are kept.
     * @param  MergeTagRegistry  $mergeTags  The merge tags.
     *
     * @throws NotFoundHttpException When there is no page at the address.
     */
    public function __invoke(Request $request, SendStore $store, MergeTagRegistry $mergeTags): View
    {
        $campaign = $request->route('campaign');
        if (! ArchivePages::enabled() || ! is_string($campaign) || ! self::isCampaign($campaign)) {
            throw new NotFoundHttpException;
        }

        $send = $store->archived($campaign);
        $url = $send instanceof ArchivedSend ? ArchivePages::url($send->site, $campaign) : null;
        if (! $send instanceof ArchivedSend || $url === null || ! self::answers($request, $url)) {
            throw new NotFoundHttpException;
        }

        $email = new ArchivedEmail($mergeTags, ServiceProvider::unsubscribePlaceholder());
        $title = $email->filled($send->subject, $send->sharedValues);
        $description = $email->filled($send->preheader, $send->sharedValues);
        $site = Sites::get($send->site);
        $name = $site instanceof Site ? $site->name() : null;

        /** @var view-string $headView The add-on's own view, which a host may override but not remove. */
        $headView = 'aether-email-builder::archive.head';
        $head = view($headView, [
            'url' => $url,
            'title' => $title,
            'description' => $description,
            'siteName' => is_string($name) ? $name : '',
        ])->render();

        $layout = config('aether-email-builder.archive.layout');

        $page = new View;
        $page->template('aether-email-builder::archive.show');
        $page->layout(is_string($layout) && $layout !== '' ? $layout : 'aether-email-builder::archive.layout');
        $page->with([
            // Escaped here: a layout written in Antlers prints a value as it is, and Blade leaves these alone
            'title' => new HtmlString(e($title)),
            'description' => new HtmlString(e($description)),
            'canonical_url' => $url,
            'archive_head' => $head,
            'archive_lang' => SiteLanguage::tag($site instanceof Site ? $site : null),
            'email' => $email->fragment($send, $url),
        ]);

        return $page;
    }

    /**
     * Whether an identifier is an entry of the campaign collection, so a deleted campaign has no page.
     *
     * @param  string  $id  The identifier.
     */
    private static function isCampaign(string $id): bool
    {
        $entry = Entries::find($id);
        $collection = $entry instanceof Entry ? $entry->collection() : null;

        return $collection instanceof Collection && $collection->handle() === ServiceProvider::campaignCollection();
    }

    /**
     * Whether a request asked for an address: its host and path, whatever the scheme.
     *
     * @param  Request  $request  The request.
     * @param  string  $url  The address.
     */
    private static function answers(Request $request, string $url): bool
    {
        return strcasecmp((string) parse_url($url, PHP_URL_HOST), $request->getHost()) === 0
            && parse_url($url, PHP_URL_PATH) === rtrim($request->getBaseUrl().$request->getPathInfo(), '/');
    }
}
