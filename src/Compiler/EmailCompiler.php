<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

use Illuminate\Contracts\View\Factory as ViewFactory;
use InvalidArgumentException;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
use UAMSWeb\Aether\EmailBuilder\EmailSets;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;

/**
 * Compiles a template's blocks into email-safe HTML, with the mail-client workarounds in one place.
 *
 * Each block renders through its set's partial as `role="presentation"` table rows,
 * the template's layout view arranges the rows, and the shared wrapper adds the
 * document type, `lang`, the viewport and color-scheme meta tags, the hidden
 * preheader, and a fixed-width container that Outlook's Word engine reads from a
 * ghost table in conditional comments. The palette's light values are then written
 * inline on every element. The head keeps the media queries (narrow screens and
 * dark mode) and the `color-scheme` declaration, for the clients that read it. Compiling reads no request state,
 * so the same input always gives the same HTML.
 */
final class EmailCompiler
{
    /**
     * The media query that holds the dark palette, which the preview turns on or off to show the scheme chosen.
     */
    public const string DARK_MEDIA_QUERY = '@media (prefers-color-scheme: dark)';

    /**
     * The width of the email's content column, in pixels.
     */
    public const int WIDTH = 600;

    /**
     * The width an image is shown at in the content column, in pixels: the width less the cell's padding.
     */
    public const int IMAGE_WIDTH = self::WIDTH - 64;

    /**
     * The font stack every text style uses.
     */
    private const string FONT = 'Arial, Helvetica, sans-serif';

    /**
     * The heading sizes by level: font size and line height, in pixels.
     *
     * @var array<string, array{int, int}>
     */
    private const array HEADING_SIZES = ['h1' => [28, 36], 'h2' => [22, 30], 'h3' => [18, 26]];

    /**
     * The elements a rich-text block may hold: what bold, italic, links and lists render.
     *
     * @var list<string>
     */
    private const array RICH_TEXT_ELEMENTS = ['p', 'br', 'strong', 'b', 'em', 'i', 'a', 'ul', 'ol', 'li'];

    /**
     * The tallest spacer a block may ask for, in pixels.
     */
    private const int MAX_SPACER = 200;

    /**
     * Compile a template's blocks into a whole email.
     *
     * @param  EmailTemplate  $template  The template the campaign uses.
     * @param  array<mixed>  $blocks  The blocks in order: each a set's values with its `type`, or `['type' => 'text', 'text' => <html>]` for rich text.
     * @param  EmailPalette  $palette  The colors to use.
     * @param  string  $preheader  The preview text a mail client shows after the subject.
     * @param  string  $title  The document title.
     * @param  string  $lang  The language of the content, as a BCP 47 tag.
     *
     * @throws InvalidArgumentException When a block is not a set the template allows, or the language tag is malformed.
     */
    public function compile(EmailTemplate $template, array $blocks, EmailPalette $palette, string $preheader = '', string $title = '', string $lang = 'en'): CompiledEmail
    {
        return $this->document($template, $this->rows($template, $blocks, $palette), $palette, $preheader, $title, $lang);
    }

    /**
     * Render blocks as table rows, for a template's layout or a column.
     *
     * @param  EmailTemplate  $template  The template whose sets the blocks must be.
     * @param  array<mixed>  $blocks  The blocks, as {@see compile()} takes them.
     * @param  EmailPalette  $palette  The colors, for the attributes Outlook reads instead of CSS.
     * @return string The rows.
     *
     * @throws InvalidArgumentException When a block is not a set the template allows.
     */
    public function rows(EmailTemplate $template, array $blocks, EmailPalette $palette): string
    {
        $rows = '';
        foreach ($blocks as $index => $block) {
            // Refuse a block the template does not allow, rather than leave it out unseen
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if ($type !== 'text' && (! is_string($type) || ! in_array($type, $template->sets, true))) {
                $name = is_string($type) ? $type : '(no type)';

                throw new InvalidArgumentException("Block {$index} is the set '{$name}', which the email template '{$template->handle}' does not allow.");
            }

            // Refuse rich text holding an element the campaign's formatting does not offer, such as an image
            if ($type === 'text') {
                self::checkRichText($index, self::scalar($block['text'] ?? null));
            }

            // Refuse an image with no alternative text, which a reader would never hear or see, unless it is marked decorative
            if ($type === 'email_image' && ($block['decorative'] ?? false) !== true && trim(self::scalar($block['alt'] ?? null)) === '') {
                throw new InvalidArgumentException("Block {$index}, an image, has no alternative text.");
            }

            /** @var array<string, mixed> $block */
            $view = $type === 'text' ? 'aether-email-builder::email.text' : EmailSets::view($type);
            $rows .= self::render($view, [...$this->blockData($type, $block), 'palette' => $palette->light]);
        }

        return $rows;
    }

    /**
     * The row above the header that links to the email's archive page.
     *
     * @param  string  $url  The page's address.
     * @param  EmailPalette  $palette  The colors to use.
     * @return string The row.
     *
     * @throws InvalidArgumentException When the address is not an absolute web address.
     */
    public function webVersion(string $url, EmailPalette $palette): string
    {
        return self::render('aether-email-builder::email.webversion', [
            'url' => e(self::url($url, ['http', 'https'])),
            'palette' => $palette->light,
        ]);
    }

    /**
     * The header row: the sending site's logo lockup and name, and its parent entity's lockup.
     *
     * The logo's alternative text is written empty when it is blank or is the site's name.
     *
     * @param  BrandValues  $brand  The sending site's brand values.
     * @param  EmailPalette  $palette  The colors to use.
     * @return string The row.
     *
     * @throws InvalidArgumentException When a logo address is not an absolute web address.
     */
    public function header(BrandValues $brand, EmailPalette $palette): string
    {
        // The name is written under the logo, so a logo that only says it again is left out of what a screen reader reads
        $logoAlt = trim($brand->logoAlt);

        return self::render('aether-email-builder::email.header', [
            'site_name' => e($brand->siteName),
            'logo_url' => $brand->logoUrl === null ? '' : e(self::url($brand->logoUrl, ['http', 'https'])),
            'logo_alt' => $logoAlt === trim($brand->siteName) ? '' : e($logoAlt),
            'parent_name' => e($brand->parentName ?? ''),
            'parent_logo_url' => $brand->parentLogoUrl === null ? '' : e(self::url($brand->parentLogoUrl, ['http', 'https'])),
            'palette' => $palette->light,
        ]);
    }

    /**
     * The footer row: the site's notices, its name and postal address, and the unsubscribe link.
     *
     * The unsubscribe address is the sending service's placeholder, such as
     * `[unsubscribe]`, which the service replaces with each recipient's link.
     *
     * @param  BrandValues  $brand  The sending site's brand values.
     * @param  string  $unsubscribe  The unsubscribe link placeholder.
     * @param  EmailPalette  $palette  The colors to use.
     * @return string The row.
     */
    public function footer(BrandValues $brand, string $unsubscribe, EmailPalette $palette): string
    {
        return self::render('aether-email-builder::email.footer', [
            'notices' => implode('', array_map(fn (string $notice): string => '<p class="aeb-footer-text">'.e($notice).'</p>', $brand->notices)),
            'sender' => implode('<br>', array_map(e(...), [$brand->siteName, ...$brand->postalAddress])),
            'unsubscribe' => e($unsubscribe),
            'palette' => $palette->light,
        ]);
    }

    /**
     * Arrange row groups side by side, each in a column a ghost table holds for Outlook.
     *
     * The columns share the content width evenly. Each is an inline block that
     * stacks under the one before on a narrow screen; Outlook's Word engine,
     * which ignores that width, reads the table in the conditional comments.
     * The ghost table is the full content width, so a column row belongs at the
     * top level of the email, not inside another column.
     *
     * @param  list<string>  $columns  The rows of each column, from {@see rows()}.
     * @return string A row holding the columns.
     *
     * @throws InvalidArgumentException When there is no column.
     */
    public function columns(array $columns): string
    {
        if ($columns === []) {
            throw new InvalidArgumentException('A column row needs at least one column.');
        }

        return self::render('aether-email-builder::email.columns', [
            'width' => intdiv(self::WIDTH, count($columns)),
            'table_width' => self::WIDTH,
            'columns' => array_map(fn (string $rows): array => ['rows' => $rows], $columns),
        ]);
    }

    /**
     * Wrap rows in the template's layout and the shared document, and write the styles inline.
     *
     * @param  EmailTemplate  $template  The template whose layout view arranges the rows.
     * @param  string  $rows  The rows, from {@see rows()} and {@see columns()}.
     * @param  EmailPalette  $palette  The colors to use.
     * @param  string  $preheader  The preview text a mail client shows after the subject.
     * @param  string  $title  The document title.
     * @param  string  $lang  The language of the content, as a BCP 47 tag.
     * @param  list<string>  $placeholders  The sending service's link placeholders, such as `[unsubscribe]`, kept byte for byte in every link.
     *
     * @throws InvalidArgumentException When the language tag is malformed.
     */
    public function document(EmailTemplate $template, string $rows, EmailPalette $palette, string $preheader = '', string $title = '', string $lang = 'en', array $placeholders = []): CompiledEmail
    {
        if (preg_match('/\A[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*\z/', $lang) !== 1) {
            throw new InvalidArgumentException("The email language '{$lang}' is not a language tag.");
        }

        // Lay the rows out, then wrap them in the document
        $body = self::render($template->layout, ['rows' => $rows, 'palette' => $palette->light]);
        $html = self::render('aether-email-builder::email.wrapper', [
            'lang' => $lang,
            'title' => e($title),
            'preheader' => e($preheader),
            'preheader_filler' => $preheader === '' ? '' : str_repeat('&#847;&zwnj;&nbsp;', 60),
            'head_css' => self::headCss($palette),
            'body' => $body,
            'width' => self::WIDTH,
            'palette' => $palette->light,
        ]);

        // Write the light styles inline; the media queries stay in the head. The inliner saves the
        // document through libxml, and an older libxml percent-escapes a link's brackets, so each
        // placeholder link is put back as it was written
        $inlined = new CssToInlineStyles()->convert($html, self::inlineCss($palette));

        return new CompiledEmail(self::restorePlaceholders($inlined, $placeholders));
    }

    /**
     * Put back every link whose address is a placeholder percent-escaped by libxml.
     *
     * libxml 2.9 escapes `[` and `]` in an `href` when it saves HTML, so `[unsubscribe]` comes out
     * with `%5B` and `%5D` in place of its brackets and the sending service finds nothing to
     * replace; libxml 2.11 and later leave it alone. A link is put back only when its whole address decodes to a placeholder, so a
     * real address with escaped characters in it is untouched.
     *
     * @param  string  $html  The saved document.
     * @param  list<string>  $placeholders  The placeholders, as written.
     */
    public static function restorePlaceholders(string $html, array $placeholders): string
    {
        return (string) preg_replace_callback('/(\shref=")([^"]*)(")/i', static function (array $match) use ($placeholders): string {
            $written = html_entity_decode(rawurldecode($match[2]), ENT_QUOTES | ENT_HTML5);

            return in_array($written, $placeholders, true) ? $match[1].e($written).$match[3] : $match[0];
        }, $html);
    }

    /**
     * Render a view to a string.
     *
     * @param  string  $view  The view's name: the add-on's own, or a template's configured layout.
     * @param  array<string, mixed>  $data  The view's data.
     *
     * @throws InvalidArgumentException When no view has the name.
     */
    private static function render(string $view, array $data): string
    {
        $factory = app(ViewFactory::class);
        if (! $factory->exists($view)) {
            throw new InvalidArgumentException("The email view '{$view}' does not exist.");
        }

        /** @var view-string $view Checked to exist above; a layout's name comes from config, so it is not a literal. */
        return $factory->make($view, $data)->render();
    }

    /**
     * The view data of a block, with every value escaped for HTML except rich text, which is the editor's own HTML.
     *
     * @param  string  $type  The block's set handle, or `text`.
     * @param  array<string, mixed>  $block  The block's values.
     * @return array<string, mixed>
     */
    private function blockData(string $type, array $block): array
    {
        $text = fn (string $key): string => e(self::scalar($block[$key] ?? null));

        return match ($type) {
            // Rich text arrives as Bard's HTML, which the editor produced
            'text' => ['html' => self::scalar($block['text'] ?? null)],
            'email_heading' => (function () use ($block, $text): array {
                $level = 'h'.self::headingLevel($block['level'] ?? null);

                return ['text' => $text('text'), 'level' => $level, 'size' => self::HEADING_SIZES[$level][0], 'line_height' => self::HEADING_SIZES[$level][1]];
            })(),
            'email_text' => ['html' => self::paragraphs(self::scalar($block['text'] ?? null))],
            'email_button' => ['label' => $text('label'), 'url' => e(self::url($block['url'] ?? null, ['http', 'https', 'mailto', 'tel']))],
            'email_image' => self::image($block),
            'email_spacer' => ['height' => max(0, min(self::MAX_SPACER, (int) self::scalar($block['height'] ?? 24)))],
            'email_news', 'email_people', 'email_events' => self::content($block),
            default => [],
        };
    }

    /**
     * A content block's values: its heading, and each item escaped, under it or in its place.
     *
     * @param  array<string, mixed>  $block  The block, its items filled in.
     * @return array<string, mixed> The partial's values.
     */
    private static function content(array $block): array
    {
        $heading = trim(self::scalar($block['heading'] ?? null));

        return [
            'heading' => e($heading),
            'level' => $heading === '' ? 'h2' : 'h3',
            'items' => array_map(fn (array $item): array => [
                'title' => e($item['title']),
                'url' => e(self::url($item['url'], ['http', 'https'])),
                'summary' => e($item['summary']),
                'meta' => e($item['meta']),
            ], ContentSources::items($block)),
        ];
    }

    /**
     * The image partial's values: its address, a 2x source where there is one, its size and its text.
     *
     * An image picked from the container arrives with the width and height it is shown at;
     * one given by URL has no known height, so only its width is written, and `height: auto`
     * keeps its shape. A decorative image's alternative text is written empty on purpose.
     *
     * @param  array<string, mixed>  $block  The image block.
     * @return array<string, mixed> The partial's values.
     */
    private static function image(array $block): array
    {
        $width = is_int($block['width'] ?? null) && $block['width'] > 0 ? min($block['width'], self::IMAGE_WIDTH) : self::IMAGE_WIDTH;
        $height = is_int($block['height'] ?? null) && $block['height'] > 0 ? $block['height'] : null;
        // A comma ends a source in a srcset, so an address holding one is sent without it
        $srcset = is_string($block['srcset'] ?? null) && ! str_contains($block['srcset'], ',') ? self::url($block['srcset'], ['http', 'https']) : null;

        return [
            'url' => e(self::url($block['url'] ?? null, ['http', 'https'])),
            'srcset' => $srcset === null ? null : e($srcset).' 2x',
            'alt' => ($block['decorative'] ?? false) === true ? '' : e(self::scalar($block['alt'] ?? null)),
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * A block's link or image address, refused unless it is absolute and uses an allowed scheme.
     *
     * A `javascript:` or `data:` address would run, or load, in whatever renders the
     * compiled HTML, the Control Panel preview included, so only web and mail
     * addresses pass.
     *
     * @param  mixed  $value  The address.
     * @param  list<string>  $schemes  The schemes allowed.
     *
     * @throws InvalidArgumentException When the address is not absolute with an allowed scheme.
     */
    private static function url(mixed $value, array $schemes): string
    {
        $url = self::scalar($value);
        $pattern = '/\A(?:'.implode('|', $schemes).'):[^\s]+\z/i';
        if (preg_match($pattern, $url) !== 1) {
            $allowed = implode(', ', $schemes);

            throw new InvalidArgumentException("The address '{$url}' is not an absolute {$allowed} address.");
        }

        return $url;
    }

    /**
     * The level a heading block renders at: its own when it is `h1` to `h3`, otherwise 2.
     *
     * @param  mixed  $level  The block's `level` value.
     */
    public static function headingLevel(mixed $level): int
    {
        return is_string($level) && isset(self::HEADING_SIZES[$level]) ? (int) substr($level, 1) : 2;
    }

    /**
     * Refuse rich text that holds an element outside the formatting a campaign offers.
     *
     * The editor offers bold, italic, links and lists only, but Statamic renders
     * images, headings, tables and code from saved content whatever its buttons
     * offer, so content saved some other way could carry an image with no
     * alternative text or an address nobody checked.
     *
     * @param  int|string  $index  The block's position, for the error.
     * @param  string  $html  The rich text's HTML.
     *
     * @throws InvalidArgumentException When the HTML holds another element.
     */
    private static function checkRichText(int|string $index, string $html): void
    {
        preg_match_all('#<\s*/?\s*([a-zA-Z][a-zA-Z0-9-]*)#', $html, $matches);
        foreach (array_unique(array_map(strtolower(...), $matches[1])) as $element) {
            if (! in_array($element, self::RICH_TEXT_ELEMENTS, true)) {
                throw new InvalidArgumentException("Block {$index}'s rich text holds a <{$element}> element, which a campaign's rich text does not allow.");
            }
        }
    }

    /**
     * Plain text as escaped paragraphs: a blank line starts a paragraph, a single line break stays one.
     *
     * @param  string  $text  The text.
     */
    private static function paragraphs(string $text): string
    {
        $html = '';
        foreach (preg_split('/\R\s*\R/', trim($text)) ?: [] as $paragraph) {
            if (trim($paragraph) !== '') {
                $html .= '<p>'.nl2br(e(trim($paragraph)), false).'</p>';
            }
        }

        return $html;
    }

    /**
     * A block value as a string, or an empty string when it is not a scalar.
     *
     * @param  mixed  $value  The value.
     */
    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The light styles, which are written inline on every element they match.
     *
     * An image's color and font are its alternative text's, which a client that blocks images shows in its place.
     *
     * @param  EmailPalette  $palette  The colors.
     */
    private static function inlineCss(EmailPalette $palette): string
    {
        $c = $palette->light;
        $font = self::FONT;
        $css = <<<CSS
            .aeb-background { background-color: {$c['background']}; }
            .aeb-surface { background-color: {$c['surface']}; }
            .aeb-cell { padding: 0 32px; overflow-wrap: anywhere; word-break: break-word; }
            .aeb-text { color: {$c['text']}; font-family: {$font}; font-size: 16px; line-height: 24px; }
            .aeb-text p { margin: 0 0 16px 0; }
            .aeb-text a { color: {$c['link']}; text-decoration: underline; }
            .aeb-heading { color: {$c['heading']}; font-family: {$font}; font-weight: bold; margin: 0 0 16px 0; }
            .aeb-button-cell { background-color: {$c['button']}; border-radius: 4px; }
            .aeb-button-link { background-color: {$c['button']}; border: 12px solid {$c['button']}; border-left-width: 24px; border-right-width: 24px; border-radius: 4px; color: {$c['button_text']}; display: inline-block; font-family: {$font}; font-size: 16px; font-weight: bold; line-height: 20px; text-decoration: none; }
            .aeb-divider { border-top: 1px solid {$c['divider']}; font-size: 1px; line-height: 1px; }
            .aeb-image { border: 0; color: {$c['text']}; display: block; font-family: {$font}; font-size: 16px; height: auto; line-height: 24px; max-width: 100%; }
            .aeb-logo { border: 0; color: {$c['text']}; display: block; font-family: {$font}; font-size: 16px; height: auto; line-height: 24px; margin: 0 0 8px 0; max-width: 100%; }
            .aeb-site-name { color: {$c['heading']}; font-family: {$font}; font-size: 18px; font-weight: bold; line-height: 24px; margin: 0; }
            .aeb-parent { color: {$c['text']}; font-family: {$font}; font-size: 14px; line-height: 20px; margin: 4px 0 0 0; }
            .aeb-footer-text { color: {$c['text']}; font-family: {$font}; font-size: 13px; line-height: 20px; margin: 0 0 12px 0; }
            .aeb-footer-text a { color: {$c['link']}; text-decoration: underline; }
            CSS;

        foreach (self::HEADING_SIZES as $level => [$size, $lineHeight]) {
            $css .= "\n.aeb-heading-{$level} { font-size: {$size}px; line-height: {$lineHeight}px; }";
        }

        return $css;
    }

    /**
     * The media queries kept in the head: narrow screens, and the dark palette.
     *
     * @param  EmailPalette  $palette  The colors.
     */
    private static function headCss(EmailPalette $palette): string
    {
        $d = $palette->dark;

        return implode("\n", [
            ':root { color-scheme: light dark; supported-color-schemes: light dark; }',
            '@media only screen and (max-width: 620px) { .aeb-container { width: 100% !important; } .aeb-column { max-width: 100% !important; width: 100% !important; } .aeb-cell { padding-left: 16px !important; padding-right: 16px !important; } }',
            self::DARK_MEDIA_QUERY." { .aeb-background { background-color: {$d['background']} !important; } .aeb-surface { background-color: {$d['surface']} !important; } .aeb-text, .aeb-image, .aeb-logo { color: {$d['text']} !important; } .aeb-text a { color: {$d['link']} !important; } .aeb-heading { color: {$d['heading']} !important; } .aeb-button-cell { background-color: {$d['button']} !important; } .aeb-button-link { background-color: {$d['button']} !important; border-color: {$d['button']} !important; color: {$d['button_text']} !important; } .aeb-divider { border-top-color: {$d['divider']} !important; } .aeb-site-name { color: {$d['heading']} !important; } .aeb-parent, .aeb-footer-text { color: {$d['text']} !important; } .aeb-footer-text a { color: {$d['link']} !important; } }",
        ]);
    }
}
