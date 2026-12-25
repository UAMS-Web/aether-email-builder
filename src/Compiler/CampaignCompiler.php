<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

use InvalidArgumentException;
use Statamic\Assets\Asset as AssetObject;
use Statamic\Entries\Entry;
use Statamic\Exceptions\BlueprintNotFoundException;
use Statamic\Facades\Asset;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Value;
use Statamic\Fields\Values;
use Statamic\Sites\Site;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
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
     */
    public function __construct(
        private EmailCompiler $compiler,
        private EmailTemplateRegistry $templates,
        private BrandResolver $brands,
        private EmailPalette $palette,
        private string $unsubscribe,
        private MergeTagRegistry $mergeTags,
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
     *
     * @throws InvalidArgumentException When the entry's blueprint is not a registered template, it has no site, or its content is not a list of blocks.
     */
    public function read(Entry $entry): CampaignSource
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
        $content = $entry->augmentedValue(TemplateBlueprints::CONTENT_FIELD);
        $lang = $site->lang();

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

        return new CampaignSource(
            $template,
            self::blocks($content instanceof Value ? $content->value() : $content),
            $this->brands->resolve($site, $template),
            $text('subject') !== '' ? $text('subject') : $text('title'),
            $text('preheader'),
            is_string($lang) ? $lang : 'en',
            $links,
        );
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
        $rows = $this->compiler->header($source->brand, $this->palette)
            .$this->compiler->rows($source->template, $blocks, $this->palette)
            .$this->compiler->footer($source->brand, $this->unsubscribe, $this->palette);

        // Compile each registered merge tag once, as the placeholder the send fills per recipient
        $tags = $this->mergeTags->toPlaceholders(...);

        return new CompiledCampaign(
            $tags($source->subject),
            $tags($source->preheader),
            new CompiledEmail($tags($this->compiler->document($source->template, $rows, $this->palette, $source->preheader, $source->subject, $source->lang)->html)),
            $tags(PlainText::of($blocks, $source->brand, $this->unsubscribe)),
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
     * @return list<array<string, mixed>>
     *
     * @throws InvalidArgumentException When the content, or a chunk of it, is not in the shape the content field augments to.
     */
    public static function blocks(mixed $content): array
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
                throw new InvalidArgumentException("Block {$index} of the campaign content is not a block.");
            }

            /** @var array<string, mixed> $block */
            $blocks[] = self::imageUrl($index, $block);
            $index++;
        }

        return $blocks;
    }

    /**
     * Give an image block that picked an asset the asset's public address as its URL.
     *
     * Without a usable container the image set has its URL field, and an asset a block kept
     * from when it had one is left alone, so the URL the editor can see is the one compiled.
     *
     * @param  int  $index  The block's position, for the error.
     * @param  array<string, mixed>  $block  The block, as saved.
     * @return array<string, mixed> The block, with a `url` when it picked an asset.
     *
     * @throws InvalidArgumentException When the asset is not in the container, or the container has no public URL.
     */
    private static function imageUrl(int $index, array $block): array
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

        // Find the asset in the container, and use its public address
        $asset = Asset::find("{$container}::{$path}");
        if (! $asset instanceof AssetObject) {
            throw new InvalidArgumentException("Block {$index}, an image, uses '{$path}', which is not in the asset container '{$container}'. It was deleted or moved, or `aether-email-builder.email_blocks.image_container` changed since the campaign was saved: pick the image again.");
        }

        $url = $asset->absoluteUrl();
        if (! is_string($url) || $url === '') {
            throw new InvalidArgumentException("Block {$index}, an image, uses '{$path}' in the asset container '{$container}', which has no public URL. Give the container a public URL, or name one that has.");
        }

        return [...$block, 'url' => $url];
    }
}
