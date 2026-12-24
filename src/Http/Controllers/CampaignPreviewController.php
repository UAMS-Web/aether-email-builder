<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Http\Controllers;

use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Statamic\Contracts\Tokens\Token as TokenContract;
use Statamic\CP\LivePreview;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Token;
use Statamic\Tokens\Handlers\LivePreview as LivePreviewHandler;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * Serve a campaign's live preview targets: its compiled email, its plain-text part, and its preflight result.
 *
 * Each answers only a live preview token the Control Panel made for a campaign,
 * and uses the entry as the editor holds it, unsaved changes included. The token
 * is a bearer token, valid for an hour after the editor's last change, as for
 * Statamic's own live preview: without one there is nothing to show.
 */
final class CampaignPreviewController
{
    /**
     * The preview parts, which are the route's `part` values.
     *
     * @var list<string>
     */
    public const array PARTS = ['email', 'text', 'preflight'];

    /**
     * The content security policy of every preview: no scripts, forms or frames, and images and inline styles only.
     *
     * It sets no `frame-ancestors`, as Statamic's own live preview sets none for one
     * site: the Control Panel that frames the preview may be on another origin.
     */
    private const string POLICY = "default-src 'none'; img-src http: https: data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'";

    /**
     * Show one part of the campaign the request's live preview token holds.
     *
     * @param  Request  $request  The request, carrying the token in its `token` query value.
     * @param  CampaignCompiler  $compiler  The compiler.
     * @param  CampaignPreflight  $preflight  The preflight check.
     * @param  string  $part  `email`, `text` or `preflight`.
     *
     * @throws NotFoundHttpException When the request has no live preview token of a campaign.
     */
    public function __invoke(Request $request, CampaignCompiler $compiler, CampaignPreflight $preflight, string $part): Response
    {
        $entry = self::campaign($request);
        $result = $preflight->check($entry);

        // The email and its text part, or the preflight result when the campaign does not compile
        if ($part !== 'preflight') {
            try {
                $campaign = $compiler->compile($entry);

                return $part === 'text'
                    ? self::respond($campaign->text, 'text/plain')
                    : self::respond($campaign->html->html, 'text/html');
            } catch (InvalidArgumentException) {
                // Fall through to the result, which says why
            }
        }

        /** @var view-string $view The add-on's own view, which a host may override but not remove. */
        $view = 'aether-email-builder::preview.preflight';

        return self::respond(app(ViewFactory::class)->make($view, ['result' => $result])->render(), 'text/html');
    }

    /**
     * The campaign entry the request's live preview token holds.
     *
     * @param  Request  $request  The request.
     *
     * @throws NotFoundHttpException When the token is missing, is not a live preview token, or holds something other than a campaign.
     */
    private static function campaign(Request $request): Entry
    {
        $value = $request->query('token');
        $token = is_string($value) && $value !== '' ? Token::find($value) : null;
        if (! $token instanceof TokenContract || $token->handler() !== LivePreviewHandler::class) {
            throw new NotFoundHttpException('There is no live preview of a campaign here.');
        }

        $item = app(LivePreview::class)->item($token);
        $collection = $item instanceof Entry ? $item->collection() : null;
        if (! $item instanceof Entry || ! $collection instanceof Collection || $collection->handle() !== ServiceProvider::campaignCollection()) {
            throw new NotFoundHttpException('There is no live preview of a campaign here.');
        }

        return $item;
    }

    /**
     * A preview response that may not run scripts or be cached, and that sends no referrer, so the token in its address goes nowhere.
     *
     * @param  string  $body  The response body.
     * @param  string  $type  The media type, without its character set.
     */
    private static function respond(string $body, string $type): Response
    {
        return new Response($body, 200, [
            'Content-Type' => "{$type}; charset=UTF-8",
            'Content-Security-Policy' => self::POLICY,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
