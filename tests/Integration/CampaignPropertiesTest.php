<?php

declare(strict_types=1);

use Random\Engine\Mt19937;
use Random\Randomizer;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;

/**
 * Over generated block trees, no compiled campaign lacks an unsubscribe link, the postal address, a text part, or alt text on an image.
 *
 * The trees come from a fixed seed, so a failure reproduces. Set AEB_PROPERTY_SEED
 * to try other trees.
 *
 * @command  vendor/bin/pest tests/Integration/CampaignPropertiesTest.php
 */

/**
 * A piece of text drawn from words, markup and characters that need escaping.
 *
 * @param  Randomizer  $random  The seeded source.
 */
function propertyText(Randomizer $random): string
{
    $words = ['clinic', 'Café', '<b>', '&', '"quoted"', "it's", '{{ title }}', 'naïve', '日本', ' ', "\n", 'https://example.com'];
    $text = '';
    for ($i = $random->getInt(0, 8); $i > 0; $i--) {
        $text .= $words[$random->getInt(0, count($words) - 1)].' ';
    }

    return $text;
}

/**
 * A block tree of up to twelve blocks, each of a random set or rich text.
 *
 * @param  Randomizer  $random  The seeded source.
 * @return list<array<string, mixed>>
 */
function propertyBlocks(Randomizer $random): array
{
    $blocks = [];
    for ($i = $random->getInt(0, 12); $i > 0; $i--) {
        $blocks[] = match ($random->getInt(0, 6)) {
            0 => ['type' => 'email_heading', 'text' => propertyText($random), 'level' => ['h1', 'h2', 'h3', 'h9'][$random->getInt(0, 3)]],
            1 => ['type' => 'email_text', 'text' => propertyText($random)],
            2 => ['type' => 'email_button', 'label' => propertyText($random), 'url' => 'https://example.com/'.$random->getInt(0, 99)],
            3 => ['type' => 'email_image', 'url' => 'https://example.com/'.$random->getInt(0, 99).'.png', 'alt' => $random->getInt(0, 9) === 0 ? ['', ' ', "\n"][$random->getInt(0, 2)] : 'Image '.propertyText($random)],
            4 => ['type' => 'email_divider'],
            5 => ['type' => 'email_spacer', 'height' => $random->getInt(-50, 400)],
            default => ['type' => 'text', 'text' => match ($random->getInt(0, 3)) {
                0 => '<p>'.e(propertyText($random)).'<a href="https://example.com/'.$random->getInt(0, 99).'">'.e(propertyText($random)).'</a></p>',
                1 => '<p>'.e(propertyText($random)).'<img src="https://example.com/'.$random->getInt(0, 99).'.gif"></p>',
                2 => '<ul><li><p><strong>'.e(propertyText($random)).'</strong></p></li></ul>',
                default => '<p>'.e(propertyText($random)).'</p>',
            }],
        };
    }

    return $blocks;
}

/**
 * The images of a compiled HTML part.
 *
 * @param  string  $html  The HTML part.
 * @return list<DOMElement>
 */
function propertyImages(string $html): array
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML($html === '' ? '<p></p>' : $html);
    libxml_clear_errors();

    $images = [];
    foreach ($document->getElementsByTagName('img') as $image) {
        $images[] = $image;
    }

    return $images;
}

it('never compiles a campaign without its unsubscribe link, postal address, text part, or image alt text', function (): void {
    $seed = (int) (getenv('AEB_PROPERTY_SEED') ?: 1706);
    $random = new Randomizer(new Mt19937($seed));
    $template = app(EmailTemplateRegistry::class)->find('newsletter');
    if (! $template instanceof EmailTemplate) {
        throw new RuntimeException('The newsletter template is not registered.');
    }

    $brand = new BrandValues('Example & Co', logoUrl: 'https://example.com/logo.png', postalAddress: ['100 Main <Street>', 'Springfield']);
    $compiler = app(CampaignCompiler::class);
    $images = 0;
    $refused = 0;
    $broken = [];
    for ($tree = 0; $tree < 150; $tree++) {
        $blocks = propertyBlocks($random);

        // A tree holding an image with no alt text, or one in rich text, is refused rather than compiled
        try {
            $campaign = $compiler->compileBlocks($template, $blocks, $brand, propertyText($random), propertyText($random));
        } catch (InvalidArgumentException $refusal) {
            $refused++;
            if (preg_match('/has no alternative text|holds a <img> element/', $refusal->getMessage()) !== 1) {
                $broken[] = "seed {$seed}, tree {$tree}: refused for another reason: {$refusal->getMessage()}";
            }

            continue;
        }

        $html = $campaign->html->html;

        // The unsubscribe link and the postal address are in both parts, and the text part is not empty
        $checks = [
            'the HTML unsubscribe link' => str_contains($html, '<a href="[unsubscribe]"'),
            'the HTML postal address' => str_contains($html, '100 Main &lt;Street&gt;<br>Springfield'),
            'the text part' => trim($campaign->text) !== '',
            'the text unsubscribe link' => str_contains($campaign->text, 'Unsubscribe: [unsubscribe]'),
            'the text postal address' => str_contains($campaign->text, "Example & Co\n100 Main <Street>\nSpringfield"),
        ];

        // Every image in the HTML part has alt text, but the logo, whose name stands under it as text
        foreach (propertyImages($html) as $index => $image) {
            $images++;
            $checks["alt text on image {$index}"] = $image->getAttribute('class') === 'aeb-logo'
                ? $image->hasAttribute('alt') && $image->getAttribute('alt') === '' && str_contains($html, 'Example &amp; Co</')
                : trim($image->getAttribute('alt')) !== '';
        }

        // Every image block's alt text, and every link's address, is in the text part
        foreach ($blocks as $index => $block) {
            if ($block['type'] === 'text' && is_string($block['text'] ?? null) && preg_match('#href="([^"]+)"#', $block['text'], $link) === 1) {
                $checks["block {$index}'s link address in the text part"] = str_contains($campaign->text, $link[1]);
            }

            if ($block['type'] === 'email_image' && is_string($block['alt'] ?? null)) {
                $checks["block {$index}'s alt text in the text part"] = str_contains($campaign->text, '['.trim($block['alt']).']');
            }
        }

        foreach (array_keys(array_filter($checks, fn (bool $held): bool => ! $held)) as $check) {
            $broken[] = "seed {$seed}, tree {$tree}: {$check}";
        }
    }

    // Some trees were refused and some compiled, and the compiled ones held images beyond their logos
    expect($broken)->toBe([])
        ->and($refused)->toBeGreaterThan(10)
        ->and($refused)->toBeLessThan(140)
        ->and($images)->toBeGreaterThan(150 - $refused);
});
