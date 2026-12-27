<?php

declare(strict_types=1);

use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Compiler\PlainText;

/**
 * The plain-text part says what the HTML part says, from the same blocks.
 *
 * @command  vendor/bin/pest tests/Unit/PlainTextTest.php
 */
/**
 * The text part of one block, from a site with no address.
 *
 * @param  array<mixed>  $block  The block.
 */
function textOfBlock(array $block): string
{
    $typed = [];
    foreach ($block as $key => $value) {
        if (is_string($key)) {
            $typed[$key] = $value;
        }
    }

    return PlainText::of([$typed], new BrandValues('Site'), '[unsubscribe]');
}

it('writes each block as text', function (array $block, string $text): void {
    expect(textOfBlock($block))->toBe("Site\n\n{$text}\n\n----------\n\nSite\n\nUnsubscribe: [unsubscribe]\n");
})->with([
    'a heading' => [['type' => 'email_heading', 'text' => ' Hours '], 'Hours'],
    'text paragraphs' => [['type' => 'email_text', 'text' => "One\nline two\n \nTwo"], "One\nline two\n\nTwo"],
    'a button' => [['type' => 'email_button', 'label' => 'Go', 'url' => 'https://example.com/'], 'Go: https://example.com/'],
    'an image' => [['type' => 'email_image', 'url' => 'https://example.com/a.png', 'alt' => 'A photo'], '[A photo]'],
    'a divider' => [['type' => 'email_divider'], '----------'],
    'a link' => [['type' => 'text', 'text' => '<p>See <a href="https://example.com/?a=1&amp;b=2">the <b>page</b></a>.</p>'], 'See the page (https://example.com/?a=1&b=2).'],
    'a link whose text is its address' => [['type' => 'text', 'text' => '<p><a href="https://example.com/">https://example.com/</a></p>'], 'https://example.com/'],
    'a list and line breaks' => [['type' => 'text', 'text' => '<p>A<br>B</p><ul><li><p>One</p></li><li><p>Two &amp; three</p></li></ul>'], "A\nB\n\n- One\n\n- Two & three"],
    'a numbered list' => [['type' => 'text', 'text' => '<ol><li><p>Call</p></li><li><p>Arrive</p></li></ol><p>Then</p><ol><li><p>Rest</p></li></ol>'], "1. Call\n\n2. Arrive\n\nThen\n\n1. Rest"],
    'a numbered list that starts later' => [['type' => 'text', 'text' => '<ol start="4"><li><p>Fourth</p></li><li><p>Fifth</p></li></ol>'], "4. Fourth\n\n5. Fifth"],
    'a list inside a numbered list' => [['type' => 'text', 'text' => '<ol><li><p>Pack</p><ul><li><p>Card</p></li></ul></li><li><p>Go</p></li></ol>'], "1. Pack\n\n- Card\n\n2. Go"],
]);

it('leaves out a spacer and an empty block', function (): void {
    expect(PlainText::of([['type' => 'email_spacer', 'height' => 20], ['type' => 'text', 'text' => '<p> </p>']], new BrandValues('Site'), 'X'))
        ->toBe("Site\n\n----------\n\nSite\n\nUnsubscribe: X\n");
});

it('carries the parent entity, the notices and the postal address', function (): void {
    $brand = new BrandValues('Site', parentName: 'Parent', postalAddress: ['1 Main St', 'Town'], notices: ['Notice one', 'Notice two']);

    expect(PlainText::of([], $brand, '[unsubscribe]'))
        ->toBe("Site\nParent\n\n----------\n\nNotice one\n\nNotice two\n\nSite\n1 Main St\nTown\n\nUnsubscribe: [unsubscribe]\n");
});
