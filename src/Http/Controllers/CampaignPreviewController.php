<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Http\Controllers;

use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Statamic\Auth\User as AuthUser;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use Statamic\Facades\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * Show a campaign's preview in the Control Panel: its preflight result, its compiled email and its plain-text part.
 *
 * The page previews the campaign as saved, and answers only a user who may view the
 * entry. The email is served on its own route and framed, so its markup and styles
 * stay out of the Control Panel's page.
 */
final class CampaignPreviewController
{
    /**
     * The content security policy of the framed email: no scripts, forms or frames, and images and inline styles only.
     */
    private const string POLICY = "default-src 'none'; img-src http: https: data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";

    /**
     * The preview page: the preflight result, the framed email and the plain-text part.
     *
     * @param  CampaignCompiler  $compiler  The compiler.
     * @param  CampaignPreflight  $preflight  The preflight check.
     * @param  string  $id  The campaign entry's id.
     *
     * @throws NotFoundHttpException When there is no campaign of that id.
     * @throws AccessDeniedHttpException When the user may not view it.
     */
    public function show(CampaignCompiler $compiler, CampaignPreflight $preflight, string $id): View
    {
        $entry = self::campaign($id);
        $name = $entry->value('title');

        /** @var view-string $view The add-on's own view, which a host may override but not remove. */
        $view = 'aether-email-builder::preview.show';

        return app(ViewFactory::class)->make($view, [
            'title' => is_scalar($name) && (string) $name !== '' ? __('Preview').': '.$name : __('Preview'),
            'entry' => $entry,
            'result' => $preflight->check($entry),
            'compiled' => self::compiled($compiler, $entry),
        ]);
    }

    /**
     * The compiled email alone, to be framed by the preview page.
     *
     * @param  CampaignCompiler  $compiler  The compiler.
     * @param  string  $id  The campaign entry's id.
     *
     * @throws NotFoundHttpException When there is no campaign of that id, or it does not compile.
     * @throws AccessDeniedHttpException When the user may not view it.
     */
    public function email(CampaignCompiler $compiler, string $id): Response
    {
        $compiled = self::compiled($compiler, self::campaign($id));
        if (! $compiled instanceof CompiledCampaign) {
            throw new NotFoundHttpException('The campaign does not compile; its preflight result says why.');
        }

        return new Response($compiled->html->html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => self::POLICY,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * The campaign entry of an id, when the current user may view it.
     *
     * @param  string  $id  The entry's id.
     *
     * @throws NotFoundHttpException When there is no entry of that id in the campaign collection.
     * @throws AccessDeniedHttpException When the user may not view it.
     */
    private static function campaign(string $id): Entry
    {
        $entry = Entries::find($id);
        $collection = $entry instanceof Entry ? $entry->collection() : null;
        if (! $entry instanceof Entry || ! $collection instanceof Collection || $collection->handle() !== ServiceProvider::campaignCollection()) {
            throw new NotFoundHttpException('There is no campaign of that id.');
        }

        $user = User::current();
        if (! $user instanceof AuthUser || ! $user->can('view', $entry)) {
            throw new AccessDeniedHttpException('This campaign is not yours to view.');
        }

        return $entry;
    }

    /**
     * The compiled campaign, or null when it does not compile, which its preflight result explains.
     *
     * @param  CampaignCompiler  $compiler  The compiler.
     * @param  Entry  $entry  The campaign entry.
     */
    private static function compiled(CampaignCompiler $compiler, Entry $entry): ?CompiledCampaign
    {
        try {
            return $compiler->compile($entry);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
