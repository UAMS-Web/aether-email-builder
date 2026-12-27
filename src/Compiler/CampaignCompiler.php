<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

use InvalidArgumentException;
use Statamic\Assets\Asset as AssetObject;
use Statamic\Contracts\Imaging\ImageManipulator;
use Statamic\Entries\Entry;
use Statamic\Exceptions\BlueprintNotFoundException;
use Statamic\Facades\Asset;
use Statamic\Facades\Glide;
use Statamic\Facades\Image;
use Statamic\Facades\Site as Sites;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Value;
use Statamic\Fields\Values;
use Statamic\Sites\Site;
use UAMSWeb\Aether\EmailBuilder\Archive\ArchivePages;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
use UAMSWeb\Aether\EmailBuilder\EmailSets;
use UAMSWeb\Aether\EmailBuilder\Links\LinkPass;
use UAMSWeb\Aether\EmailBuilder\Links\LinkSettings;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;
use UAMSWeb\Aether\EmailBuilder\Templates\TemplateBlueprints;

/**
 * Compiles a campaign entry into its HTML and plain-text parts.
 *
 * The header and footer come from the sending site's brand values, never from
 * the campaign, so no field can change the lockup or remove the postal address
 * and the unsubscribe link. {@see compileBlocks()} is the pure core: the same
 * template, blocks, brand values, palette and text give the same parts.
 */
final readonly class CampaignCompiler
{
    /**
     * Hold what a compile reads besides the campaign.
     *
     * @param  EmailCompiler  $compiler  The email compiler.
     * @param  EmailTemplateRegistry  $templates  The registered templates.
     * @param  BrandResolver  $brands  The sending sites' brand values.
     * @param  EmailPalette  $palette  The colors to use.
     * @param  string  $unsubscribe  The unsubscribe link placeholder the sending service fills in.
     * @param  MergeTagRegistry  $mergeTags  The merge tags, which compile to placeholders.
     * @param  ContentSources  $content  What the content sets list.
     */
    public function __construct(
        private EmailCompiler $compiler,
        private EmailTemplateRegistry $templates,
        private BrandResolver $brands,
        private EmailPalette $palette,
        private string $unsubscribe,
        private MergeTagRegistry $mergeTags,
        private ContentSources $content,
    ) {}

    /**
     * Compile a campaign entry.
     *
     * @param  Entry  $entry  The campaign.
     *
     * @throws InvalidArgumentException When the entry's blueprint is not a registered template, or a block cannot be compiled.
     */
    public function compile(Entry $entry): CompiledCampaign
    {
        return $this->compileSource($this->read($entry));
    }

    /**
     * Read what a campaign entry is compiled from.
     *
     * @param  Entry  $entry  The campaign.
     * @param  list<array<string, mixed>>|null  $blocks  The blocks of a send already frozen, taken in place of reading the content and what it lists again.
     *
     * @throws InvalidArgumentException When the entry's blueprint is not a registered template, it has no site, or its content is not a list of blocks.
     */
    public function read(Entry $entry, ?array $blocks = null): CampaignSource
    {
        // Find the template the campaign was written on
        // An entry whose blueprint was removed, such as one for a template no longer registered, has none
        $id = $entry->id();
        $campaign = is_string($id) ? "The campaign '{$id}'" : 'The unsaved campaign';
        try {
            $blueprint = $entry->blueprint();
        } catch (BlueprintNotFoundException) {
            throw new InvalidArgumentException("{$campaign} uses a blueprint that no longer exists, so it has no registered email template.");
        }

        $handle = $blueprint instanceof Blueprint ? $blueprint->handle() : null;

        $template = is_string($handle) ? $this->templates->find($handle) : null;
        if (! $template instanceof EmailTemplate) {
            $name = is_string($handle) ? $handle : '(none)';

            throw new InvalidArgumentException("{$campaign} uses the blueprint '{$name}', which is not a registered email template.");
        }

        // Find the site it is sent from
        $site = $entry->site();
        if (! $site instanceof Site) {
            throw new InvalidArgumentException('The campaign has no site to send from.');
        }

        // Read each value as the editor holds it in live preview, else as a localization inherits it from its origin
        $text = fn (string $key): string => is_scalar($value = $entry->hasSupplement($key) ? $entry->getSupplement($key) : $entry->value($key)) ? trim((string) $value) : '';

        // Resolve links against the site, and tag them with the campaign's UTM values or the configured defaults
        $defaults = LinkSettings::defaults(config('aether-email-builder.links'));
        $slug = $entry->slug();
        $campaignHandle = $text('utm_campaign') !== '' ? $text('utm_campaign') : (is_string($slug) && $slug !== '' ? $slug : (is_string($id) ? $id : 'campaign'));
        $absolute = $site->absoluteUrl();
        $links = new LinkSettings(is_string($absolute) ? $absolute : null, [
            'utm_source' => $text('utm_source') !== '' ? $text('utm_source') : $defaults['utm_source'],
            'utm_medium' => $text('utm_medium') !== '' ? $text('utm_medium') : $defaults['utm_medium'],
            'utm_campaign' => $campaignHandle,
        ], [$this->unsubscribe, '[webversion]']);

        // Link the email to the archive page the campaign will have once it is sent
        $siteHandle = $site->handle();
        $webVersion = is_string($id) && is_string($siteHandle) ? ArchivePages::url($siteHandle, $id) : null;

        return new CampaignSource(
            $template,
            // What a content block lists is read now, so the compiled email holds it as it was
            $blocks ?? $this->content->fill($this->contentBlocks($entry, $site), $site),
            $this->brands->resolve($site, $template),
            $text('subject') !== '' ? $text('subject') : $text('title'),
            $text('preheader'),
            SiteLanguage::tag($site),
            $links,
            $webVersion,
        );
    }

    /**
     * Read a campaign's content as blocks, augmented with its own site as the current one.
     *
     * Bard resolves an entry link to the linked entry's localization in the current site, and
     * the link pass joins that path to the campaign site's address, so a Control Panel request
     * with another site selected, or a CLI or queued send, would link to the other site's path.
     * The current site is put back afterward, even when reading throws; it is only changed when
     * it differs, so a current site the request's address decides is not pinned by a compile.
     *
     * @param  Entry  $entry  The campaign.
     * @param  Site  $site  The site it is sent from.
     * @return list<array<string, mixed>>
     *
     * @throws InvalidArgumentException When the content is not a list of blocks, or an image block cannot be read.
     */
    private function contentBlocks(Entry $entry, Site $site): array
    {
        $previous = Sites::current();
        $previous = $previous instanceof Site ? $previous->handle() : null;

        $switch = $previous !== $site->handle();
        if ($switch) {
            Sites::setCurrent($site->handle());
        }

        try {
            $content = $entry->augmentedValue(TemplateBlueprints::CONTENT_FIELD);

            return self::blocks($content instanceof Value ? $content->value() : $content, is_string($origin = $site->absoluteUrl()) ? $origin : null);
        } finally {
            if ($switch) {
                Sites::setCurrent($previous);
            }
        }
    }

    /**
     * Compile blocks into a campaign's HTML and plain-text parts.
     *
     * @param  EmailTemplate  $template  The campaign's template.
     * @param  list<array<string, mixed>>  $blocks  The blocks, as {@see EmailCompiler::rows()} takes them.
     * @param  BrandValues  $brand  The sending site's brand values.
     * @param  string  $subject  The subject line.
     * @param  string  $preheader  The preview text a mail client shows after the subject.
     * @param  string  $lang  The language of the content, as a BCP 47 tag.
     *
     * @throws InvalidArgumentException When a block cannot be compiled.
     */
    public function compileBlocks(EmailTemplate $template, array $blocks, BrandValues $brand, string $subject, string $preheader = '', string $lang = 'en'): CompiledCampaign
    {
        return $this->compileSource(new CampaignSource($template, $blocks, $brand, $subject, $preheader, $lang));
    }

    /**
     * Compile what a campaign is compiled from into its HTML and plain-text parts.
     *
     * @param  CampaignSource  $source  The campaign's template, blocks, brand values and text.
     *
     * @throws InvalidArgumentException When a block cannot be compiled.
     */
    public function compileSource(CampaignSource $source): CompiledCampaign
    {
        // Make every link absolute and tagged once, so the HTML and text parts carry the same addresses
        $blocks = LinkPass::apply($source->blocks, $source->links);
        $rows = ($source->webVersion === null ? '' : $this->compiler->webVersion($source->webVersion, $this->palette))
            .$this->compiler->header($source->brand, $this->palette)
            .$this->compiler->rows($source->template, $blocks, $this->palette)
            .$this->compiler->footer($source->brand, $this->unsubscribe, $this->palette);

        // Compile each registered merge tag once, as the placeholder the send fills per recipient
        $tags = $this->mergeTags->toPlaceholders(...);

        return new CompiledCampaign(
            $tags($source->subject),
            $tags($source->preheader),
            new CompiledEmail($tags($this->compiler->document($source->template, $rows, $this->palette, $source->preheader, $source->subject, $source->lang, [$this->unsubscribe, ...$source->links->placeholders])->html)),
            $tags(PlainText::of($blocks, $source->brand, $this->unsubscribe, $source->webVersion)),
        );
    }

    /**
     * The unsubscribe link placeholder the footer carries.
     */
    public function unsubscribePlaceholder(): string
    {
        return $this->unsubscribe;
    }

    /**
     * The blocks of a campaign's augmented content.
     *
     * @param  mixed  $content  The content field's augmented value: rich-text chunks and sets, or null when empty.
     * @param  ?string  $origin  The sending site's address, which a resized image's relative address is joined to; null for the app's URL.
     * @return list<array<string, mixed>>
     *
     * @throws InvalidArgumentException When the content, or a chunk of it, is not in the shape the content field augments to.
     */
    public static function blocks(mixed $content, ?string $origin = null): array
    {
        if ($content !== null && ! is_iterable($content)) {
            throw new InvalidArgumentException('The campaign content is not a list of blocks.');
        }

        $blocks = [];
        $index = 0;
        foreach ($content ?? [] as $block) {
            // Read a set's values as they were saved, and keep a text chunk as it is
            $block = $block instanceof Values ? $block->toRawArray() : $block;
            if (! is_array($block)) {
                throw new InvalidArgumentException(BlockNumber::label($index).' of the campaign content is not a block.');
            }

            /** @var array<string, mixed> $block */
            $blocks[] = self::image($index, $block, $origin);
            $index++;
        }

        return $blocks;
    }

    /**
     * Give an image block that picked an asset the address, size and 2x source it is sent with.
     *
     * A still image is resized by Glide to the width it is shown at, and to twice that for
     * a high-density screen, on the sending site's address. A GIF or an SVG is sent as
     * uploaded, since resizing keeps only a GIF's first frame. The block also carries the
     * asset's size in bytes and whether it is animated, for the preflight weight rule.
     *
     * Without a usable container the image set has its URL field, and an asset a block kept
     * from when it had one is left alone, so the URL the editor can see is the one compiled.
     *
     * @param  int  $index  The block's position, for the error.
     * @param  array<string, mixed>  $block  The block, as saved.
     * @param  ?string  $origin  The sending site's address, or null for the app's URL.
     * @return array<string, mixed> The block, with its address and size when it picked an asset.
     *
     * @throws InvalidArgumentException When the asset is not in the container, or one sent as uploaded has no public URL.
     */
    private static function image(int $index, array $block, ?string $origin): array
    {
        // Leave a block that picked no asset, or one saved while the set had its URL field
        $path = $block[EmailSets::IMAGE_ASSET] ?? null;
        $path = is_array($path) ? ($path[0] ?? null) : $path;
        if (($block['type'] ?? null) !== 'email_image' || ! is_string($path) || $path === '') {
            return $block;
        }

        $container = app(EmailSets::class)->imageContainer();
        if ($container === null) {
            return $block;
        }

        // Find the asset in the container
        $asset = Asset::find("{$container}::{$path}");
        if (! $asset instanceof AssetObject) {
            throw new InvalidArgumentException(BlockNumber::label($index).", an image, uses '{$path}', which is not in the asset container '{$container}'. It was deleted or moved, or `aether-email-builder.email_blocks.image_container` changed since the campaign was saved: pick the image again.");
        }

        // Show it at the column width, or narrower when the image is, keeping its shape
        $natural = is_numeric($asset->width()) ? (int) $asset->width() : 0;
        $naturalHeight = is_numeric($asset->height()) ? (int) $asset->height() : 0;
        $width = $natural > 0 ? min($natural, EmailCompiler::IMAGE_WIDTH) : EmailCompiler::IMAGE_WIDTH;
        $height = $natural > 0 && $naturalHeight > 0 && self::heightIsTrusted($asset) ? (int) round($naturalHeight * $width / $natural) : null;
        $animated = self::animated($asset);
        $size = $asset->size();
        $sized = [...$block, 'width' => $width, 'height' => $height, 'asset_bytes' => $size, 'asset_animated' => $animated, 'asset_id' => "{$container}::{$path}"];

        // Send a GIF or an SVG as uploaded, since resizing keeps only a GIF's first frame
        if ($animated || in_array(strtolower((string) $asset->extension()), ['gif', 'svg'], true)) {
            $url = $asset->absoluteUrl();
            if (! is_string($url) || $url === '') {
                throw new InvalidArgumentException(BlockNumber::label($index).", an image, uses '{$path}' in the asset container '{$container}', which has no public URL. Give the container a public URL, or name one that has.");
            }

            return [...$sized, 'url' => $url, 'srcset' => null];
        }

        // Resize a still image, with a 2x source when the image is wide enough to give one
        $glide = function (int $w) use ($asset, $origin, $path, $container): string {
            $manipulator = Image::manipulate($asset);
            $url = $manipulator instanceof ImageManipulator ? $manipulator->params(['w' => $w, 'fit' => 'max'])->build() : null;
            if (! is_string($url) || $url === '') {
                throw new InvalidArgumentException("Glide gave no address for the image '{$path}' in the asset container '{$container}'.");
            }

            return self::absolute($url, $origin);
        };

        return [...$sized, 'url' => $glide($width), 'srcset' => $natural > $width ? $glide($width * 2) : null];
    }

    /**
     * Whether an asset is an animated GIF: one with more than one frame.
     *
     * Each frame of a GIF starts with a graphic control extension followed by an image
     * descriptor or another extension, so two of them mean two frames.
     *
     * @param  AssetObject  $asset  The asset.
     */
    private static function animated(AssetObject $asset): bool
    {
        if (strtolower((string) $asset->extension()) !== 'gif') {
            return false;
        }

        $contents = $asset->contents();

        // A looping GIF names the NETSCAPE2.0 extension; any other has a frame control block per frame
        return is_string($contents) && (str_contains($contents, "\x21\xFF\x0B".'NETSCAPE2.0') || preg_match_all('/\x21\xF9\x04.{4}\x00[\x2C\x21]/s', $contents) > 1);
    }

    /**
     * Whether an asset's stored height matches the image Glide sends.
     *
     * Statamic swaps a rotated photo's width and height from its EXIF orientation only when
     * PHP has the exif extension, while Glide always rotates it; without the extension a
     * JPEG's height may be its width, so none is written and the client keeps its shape.
     *
     * @param  AssetObject  $asset  The asset.
     */
    private static function heightIsTrusted(AssetObject $asset): bool
    {
        return function_exists('exif_read_data') || ! in_array(strtolower((string) $asset->extension()), ['jpg', 'jpeg'], true);
    }

    /**
     * Make a relative Glide address absolute on the sending site.
     *
     * Glide's route answers under every site's address and checks its signature against the
     * path after the site that served it, so a routed address goes under the sending site's
     * full address, with the current site's prefix the builder wrote taken off. A statically
     * cached image is a file at the root of the app, so it gets only the scheme and host.
     *
     * @param  string  $url  The address, absolute or relative to the root.
     * @param  ?string  $origin  The sending site's address, or null for the app's URL.
     */
    private static function absolute(string $url, ?string $origin): string
    {
        if (preg_match('#\Ahttps?://#i', $url) === 1) {
            return $url;
        }

        $base = $origin ?? config('app.url');

        // Glide's route answers under each site's address, and the builder wrote the current site's: swap in the sending site's
        if (! Glide::isUsingHybridCaching() && ! Glide::shouldServeDirectly() && is_string($base)) {
            $site = Sites::current();
            $current = $site instanceof Site ? $site->absoluteUrl() : null;
            $prefix = is_string($current) ? rtrim((string) parse_url($current, PHP_URL_PATH), '/') : '';
            if ($prefix !== '' && str_starts_with($url, $prefix.'/')) {
                $url = substr($url, strlen($prefix));
            }

            return rtrim($base, '/').'/'.ltrim($url, '/');
        }
        $parts = is_string($base) ? parse_url($base) : false;
        $root = is_array($parts) && isset($parts['scheme'], $parts['host']) ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '') : '';

        return $root.'/'.ltrim($url, '/');
    }
}
