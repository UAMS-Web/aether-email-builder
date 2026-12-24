<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

use InvalidArgumentException;
use Statamic\Entries\Entry;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Value;
use Statamic\Fields\Values;
use Statamic\Sites\Site;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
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
     */
    public function __construct(
        private EmailCompiler $compiler,
        private EmailTemplateRegistry $templates,
        private BrandResolver $brands,
        private EmailPalette $palette,
        private string $unsubscribe,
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
        // Find the template the campaign was written on
        $blueprint = $entry->blueprint();
        $handle = $blueprint instanceof Blueprint ? $blueprint->handle() : null;
        $template = is_string($handle) ? $this->templates->find($handle) : null;
        if (! $template instanceof EmailTemplate) {
            $id = $entry->id();
            $name = is_string($handle) ? $handle : '(none)';
            $campaign = is_string($id) ? "The campaign '{$id}'" : 'The unsaved campaign';

            throw new InvalidArgumentException("{$campaign} uses the blueprint '{$name}', which is not a registered email template.");
        }

        // Find the site it is sent from
        $site = $entry->site();
        if (! $site instanceof Site) {
            throw new InvalidArgumentException('The campaign has no site to send from.');
        }

        // Compile its content for its site
        // Read each value as a localization inherits it from its origin
        $text = fn (string $key): string => is_scalar($value = $entry->value($key)) ? trim((string) $value) : '';
        $content = $entry->augmentedValue(TemplateBlueprints::CONTENT_FIELD);
        $lang = $site->lang();

        return $this->compileBlocks(
            $template,
            self::blocks($content instanceof Value ? $content->value() : $content),
            $this->brands->resolve($site, $template),
            $text('subject') !== '' ? $text('subject') : $text('title'),
            $text('preheader'),
            is_string($lang) ? $lang : 'en',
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
        $rows = $this->compiler->header($brand, $this->palette)
            .$this->compiler->rows($template, $blocks, $this->palette)
            .$this->compiler->footer($brand, $this->unsubscribe, $this->palette);

        return new CompiledCampaign(
            $subject,
            $preheader,
            $this->compiler->document($template, $rows, $this->palette, $preheader, $subject, $lang),
            PlainText::of($blocks, $brand, $this->unsubscribe),
        );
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
            $blocks[] = $block;
            $index++;
        }

        return $blocks;
    }
}
