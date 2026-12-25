<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Http\Controllers;

use Illuminate\Http\Response;
use UAMSWeb\Aether\EmailBuilder\Signup\InvalidLink;
use UAMSWeb\Aether\EmailBuilder\Signup\PublicBrand;

/**
 * The shared rendering of the add-on's public signup pages, each in the sending site's brand.
 */
abstract class PublicPageController
{
    /**
     * The controller.
     *
     * @param  PublicBrand  $brands  Resolves the sending site's brand.
     */
    public function __construct(protected readonly PublicBrand $brands) {}

    /**
     * Render a public page in a site's brand.
     *
     * @param  string  $view  The page's view, under `aether-email-builder::public`.
     * @param  string|null  $site  The handle of the site whose brand the page carries; null for the default site.
     * @param  array<string, mixed>  $data  The page's data.
     * @param  int  $status  The HTTP status.
     */
    protected function page(string $view, ?string $site, array $data = [], int $status = 200): Response
    {
        $resolved = $this->brands->site($site);
        $lang = $resolved->lang();

        /** @var view-string $name One of the add-on's own public page views, which a host may override but not remove. */
        $name = match ($view) {
            'confirm' => 'aether-email-builder::public.confirm',
            'preferences' => 'aether-email-builder::public.preferences',
            'unsubscribe' => 'aether-email-builder::public.unsubscribe',
            default => 'aether-email-builder::public.message',
        };

        return new Response(view($name, [
            ...$data,
            'brand' => $this->brands->for($site),
            'lang' => is_string($lang) ? $lang : 'en',
        ])->render(), $status, ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex']);
    }

    /**
     * Render a message page: a heading and paragraphs, with an optional link.
     *
     * @param  string|null  $site  The handle of the site whose brand the page carries.
     * @param  string  $title  The heading.
     * @param  list<string>  $paragraphs  The paragraphs, as text.
     * @param  int  $status  The HTTP status.
     * @param  array{url: string, label: string}|null  $link  A link after the paragraphs.
     */
    protected function message(?string $site, string $title, array $paragraphs, int $status = 200, ?array $link = null): Response
    {
        return $this->page('message', $site, ['title' => $title, 'paragraphs' => $paragraphs, 'link' => $link], $status);
    }

    /**
     * Render the page for a refused link: 410 for an expired one, 403 for a changed one, in the default site's brand.
     */
    protected function refused(InvalidLink $link): Response
    {
        return $link->expired
            ? $this->message(null, 'This link has expired', ['Links in our emails stop working after a while, to keep your address safe. Use the link in a more recent email, or sign up again.'], 410)
            : $this->message(null, 'This link does not work', ['The link may have been changed or cut short when it was copied. Use the link exactly as it appears in the email.'], 403);
    }
}
