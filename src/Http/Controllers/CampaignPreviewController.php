<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Http\Controllers;

use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Statamic\Auth\User as AuthUser;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use Statamic\Facades\User;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledCampaign;
use UAMSWeb\Aether\EmailBuilder\Compiler\EmailCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\StampedCampaign;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;
use UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * Show a campaign's preview in the Control Panel: its preflight result, its compiled email and its plain-text part.
 *
 * The page previews the campaign as saved, and answers only a user who may view the
 * entry. The email is served on its own route and framed, so its markup and styles
 * stay out of the Control Panel's page. The page's choices (width, color scheme, and
 * email or plain text) are links carried in its query string, so they need no script.
 */
final class CampaignPreviewController
{
    /**
     * The content security policy of the framed email: no scripts, forms or frames, and images and inline styles only.
     */
    private const string POLICY = "default-src 'none'; img-src http: https: data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";

    /**
     * The choices the preview page offers, each with its values; the first value is the default.
     *
     * @var array<string, list<string>>
     */
    public const array OPTIONS = [
        'width' => ['desktop', 'mobile'],
        'scheme' => ['light', 'dark'],
        'view' => ['email', 'text'],
    ];

    /**
     * The framed email's width at each width choice; mobile is narrower than the email's 620px breakpoint.
     *
     * @var array<string, string>
     */
    public const array FRAME_WIDTHS = ['desktop' => '100%', 'mobile' => '375px'];

    /**
     * The download formats, each with its file extension and content type.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array DOWNLOADS = ['html' => ['html', 'text/html; charset=UTF-8'], 'text' => ['txt', 'text/plain; charset=UTF-8']];

    /**
     * The banner at the top of a downloaded HTML file.
     */
    public const string DOWNLOAD_BANNER = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#fff4ce" style="background-color: #fff4ce; border-collapse: collapse;"><tr><td align="center" style="padding: 12px 16px; color: #3d2e00; font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 20px;"><strong>Preview.</strong> This is a preview of a campaign, downloaded for review. It cannot be sent as it is.</td></tr></table>';

    /**
     * The line before a downloaded plain-text file.
     */
    public const string DOWNLOAD_TEXT_NOTICE = 'PREVIEW: a preview of a campaign, downloaded for review. It cannot be sent as it is.';

    /**
     * The preview page: the preflight result, the chosen view of the email, and the download links.
     *
     * @param  Request  $request  The request, whose query holds the page's choices.
     * @param  CampaignCompiler  $compiler  The compiler.
     * @param  CampaignPreflight  $preflight  The preflight check.
     * @param  string  $id  The campaign entry's id.
     *
     * @throws NotFoundHttpException When there is no campaign of that id.
     * @throws AccessDeniedHttpException When the user may not view it.
     */
    public function show(Request $request, CampaignCompiler $compiler, CampaignPreflight $preflight, string $id): View
    {
        $entry = self::campaign($id);
        $name = $entry->value('title');
        $options = self::options($request);

        /** @var view-string $view The add-on's own view, which a host may override but not remove. */
        $view = 'aether-email-builder::preview.show';

        return app(ViewFactory::class)->make($view, [
            'title' => is_scalar($name) && (string) $name !== '' ? __('Preview').': '.$name : __('Preview'),
            'entry' => $entry,
            'result' => $preflight->check($entry),
            'compiled' => self::compiled($compiler, $entry),
            'options' => $options,
            'links' => self::links($id, $options),
            'frame' => [
                'src' => self::route('aether-email-builder.preview.email', ['id' => $id]).($options['scheme'] === 'dark' ? '?scheme=dark' : ''),
                'width' => self::FRAME_WIDTHS[$options['width']],
                'title' => __('Email').', '.($options['width'] === 'mobile' ? __('mobile width') : __('desktop width')).', '.($options['scheme'] === 'dark' ? __('dark mode') : __('light mode')),
            ],
            'downloads' => [
                'html' => self::route('aether-email-builder.preview.download', ['id' => $id, 'format' => 'html']),
                'text' => self::route('aether-email-builder.preview.download', ['id' => $id, 'format' => 'text']),
            ],
        ]);
    }

    /**
     * The compiled email alone, to be framed by the preview page.
     *
     * The frame shows the chosen scheme whatever the viewer's own setting: with
     * `scheme=dark` the dark palette's media query is made to apply always, and with any
     * other scheme it is made to apply never, so a viewer whose browser prefers dark
     * still sees the light email. Only the head is changed, where the compiler writes
     * the rule, so an editor's own text quoting the media query is shown as written.
     *
     * @param  Request  $request  The request, whose `scheme` query picks the color scheme.
     * @param  CampaignCompiler  $compiler  The compiler.
     * @param  string  $id  The campaign entry's id.
     *
     * @throws NotFoundHttpException When there is no campaign of that id, or it does not compile.
     * @throws AccessDeniedHttpException When the user may not view it.
     */
    public function email(Request $request, CampaignCompiler $compiler, string $id): Response
    {
        $compiled = self::compiledOrFail($compiler, self::campaign($id));
        $html = $compiled->html->html;
        $end = stripos($html, '</head>');
        $head = $end === false ? '' : substr($html, 0, $end);
        $html = str_replace(EmailCompiler::DARK_MEDIA_QUERY, self::options($request)['scheme'] === 'dark' ? '@media all' : '@media not all', $head).substr($html, strlen($head));

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => self::POLICY,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * The compiled HTML or plain-text part as a file to save, named from the campaign's slug and stamped as a preview.
     *
     * The download is offered whatever the preflight result, so each file is stamped:
     * the HTML carries a preview banner, both parts carry the sample unsubscribe address
     * in place of the placeholder, and the text starts with a notice. A file therefore
     * cannot leave the app and go out as the campaign without the preflight gate (#7, #14).
     *
     * @param  CampaignCompiler  $compiler  The compiler.
     * @param  string  $id  The campaign entry's id.
     * @param  string  $format  `html` or `text`; the route admits no other.
     *
     * @throws NotFoundHttpException When there is no campaign of that id, it does not compile, or the format is unknown.
     * @throws AccessDeniedHttpException When the user may not view it.
     */
    public function download(CampaignCompiler $compiler, string $id, string $format): Response
    {
        if (! array_key_exists($format, self::DOWNLOADS)) {
            throw new NotFoundHttpException('There is no download of that format.');
        }

        $entry = self::campaign($id);
        $compiled = self::compiledOrFail($compiler, $entry);
        [$extension, $type] = self::DOWNLOADS[$format];

        $stamped = new StampedCampaign($compiled, ServiceProvider::unsubscribePlaceholder(), self::DOWNLOAD_BANNER, self::DOWNLOAD_TEXT_NOTICE);

        return new Response($format === 'html' ? $stamped->html() : $stamped->text(), 200, [
            'Content-Type' => $type,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, self::fileName($entry).'.'.$extension),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The page's choices from the request's query, each falling back to its default when absent or unknown.
     *
     * @param  Request  $request  The request.
     * @return array<string, string>
     */
    public static function options(Request $request): array
    {
        $options = [];
        foreach (self::OPTIONS as $name => $values) {
            $value = $request->query($name);
            $options[$name] = is_string($value) && in_array($value, $values, true) ? $value : $values[0];
        }

        return $options;
    }

    /**
     * Each choice's link: the page with that one choice changed and the others kept.
     *
     * @param  string  $id  The campaign entry's id.
     * @param  array<string, string>  $options  The current choices.
     * @return array<string, array<string, array{url: string, current: bool}>>
     */
    private static function links(string $id, array $options): array
    {
        $links = [];
        foreach (self::OPTIONS as $name => $values) {
            foreach ($values as $value) {
                $links[$name][$value] = [
                    'url' => self::route('aether-email-builder.preview', ['id' => $id]).'?'.http_build_query([...$options, $name => $value]),
                    'current' => $options[$name] === $value,
                ];
            }
        }

        return $links;
    }

    /**
     * The address of one of the add-on's Control Panel routes.
     *
     * @param  string  $name  The route's name.
     * @param  array<string, string>  $parameters  The route's parameters.
     *
     * @throws LogicException When the route is not registered, which the add-on's own routes file rules out.
     */
    private static function route(string $name, array $parameters): string
    {
        $url = cp_route($name, $parameters);
        if (! is_string($url)) {
            throw new LogicException("The Control Panel route [{$name}] is not registered.");
        }

        return $url;
    }

    /**
     * The base name of a downloaded file: the campaign's slug, or `campaign` when it has none.
     *
     * @param  Entry  $entry  The campaign entry.
     */
    private static function fileName(Entry $entry): string
    {
        $slug = $entry->slug();
        $name = is_string($slug) ? Str::slug($slug) : '';

        return $name === '' ? 'campaign' : $name;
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
     * The compiled campaign, for a route that has nothing to show when it does not compile.
     *
     * @param  CampaignCompiler  $compiler  The compiler.
     * @param  Entry  $entry  The campaign entry.
     *
     * @throws NotFoundHttpException When the campaign does not compile.
     */
    private static function compiledOrFail(CampaignCompiler $compiler, Entry $entry): CompiledCampaign
    {
        $compiled = self::compiled($compiler, $entry);
        if (! $compiled instanceof CompiledCampaign) {
            throw new NotFoundHttpException('The campaign does not compile; its preflight result says why.');
        }

        return $compiled;
    }

    /**
     * The compiled campaign, or null when it does not compile, which its preflight result explains.
     *
     * @param  CampaignCompiler  $compiler  The compiler.
     * @param  Entry  $entry  The campaign entry.
     */
    private static function compiled(CampaignCompiler $compiler, Entry $entry): ?CompiledCampaign
    {
        // Show each merge tag with its sample value, as a recipient would see a value
        try {
            return app(MergeTagRegistry::class)->fillSamples($compiler->compile($entry));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
