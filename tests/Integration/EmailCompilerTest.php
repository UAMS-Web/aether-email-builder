<?php

declare(strict_types=1);

use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Compiler\CompiledEmail;
use UAMSWeb\Aether\EmailBuilder\Compiler\EmailCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\EmailPalette;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;

/**
 * The compiler's output carries the mail-client workarounds: the wrapper, ghost tables, the bulletproof button, dark mode and inline styles.
 *
 * The golden files under tests/Fixtures/email are the compiled output, byte for
 * byte. After a deliberate change to the output, write them again with
 * `AEB_WRITE_GOLDEN=1 vendor/bin/pest tests/Integration/EmailCompilerTest.php`
 * and review the diff before committing it.
 *
 * @command  vendor/bin/pest tests/Integration/EmailCompilerTest.php
 */

/**
 * The newsletter template.
 */
function newsletterTemplate(): EmailTemplate
{
    $template = app(EmailTemplateRegistry::class)->find('newsletter');
    if (! $template instanceof EmailTemplate) {
        throw new RuntimeException('The newsletter template is not registered.');
    }

    return $template;
}

/**
 * One block of every set, and a rich-text block.
 *
 * @return list<array<string, mixed>>
 */
function everyBlock(): array
{
    return [
        ['type' => 'email_heading', 'text' => 'Spring update & <news>', 'level' => 'h1'],
        ['type' => 'email_text', 'text' => "First line\nsecond line\n\nA second paragraph"],
        ['type' => 'text', 'text' => '<p>Rich text with <a href="https://example.com/more">a link</a></p>'],
        ['type' => 'email_button', 'label' => 'Read more', 'url' => 'https://example.com/?a=1&b=2'],
        ['type' => 'email_image', 'url' => 'https://example.com/photo.png', 'alt' => 'A photo'],
        ['type' => 'email_divider'],
        ['type' => 'email_spacer', 'height' => 32],
    ];
}

/**
 * Compare HTML with a golden file, or write the file when AEB_WRITE_GOLDEN is set.
 *
 * @param  string  $name  The golden file's name, without the extension.
 * @param  string  $html  The compiled HTML.
 */
function expectGolden(string $name, string $html): void
{
    $path = __DIR__.'/../Fixtures/email/'.$name.'.html';
    if (getenv('AEB_WRITE_GOLDEN') !== false) {
        file_put_contents($path, $html);
    }

    $golden = file_get_contents($path);
    if ($golden === false) {
        throw new RuntimeException("The golden file {$name}.html cannot be read.");
    }

    // Compare with line endings made alike, so a checkout's line endings do not matter
    expect(str_replace("\r\n", "\n", $html))->toBe(str_replace("\r\n", "\n", $golden));
}

/**
 * Parse compiled HTML for querying, as a mail client's parser reads it.
 *
 * @param  string  $html  The compiled HTML.
 */
function parsedEmail(string $html): DOMXPath
{
    if ($html === '') {
        throw new RuntimeException('The compiled HTML is empty.');
    }

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

/**
 * The elements an XPath query finds.
 *
 * @param  DOMXPath  $xpath  The parsed email.
 * @param  string  $query  The query.
 * @return list<DOMElement>
 */
function emailElements(DOMXPath $xpath, string $query): array
{
    $found = [];
    foreach ($xpath->query($query) ?: [] as $node) {
        if ($node instanceof DOMElement) {
            $found[] = $node;
        }
    }

    return $found;
}

/**
 * The compiled two-column row: a text block on each side.
 */
function twoColumnEmail(): CompiledEmail
{
    $compiler = new EmailCompiler;
    $palette = EmailPalette::fromConfig(null);
    $template = newsletterTemplate();
    $row = $compiler->columns([
        $compiler->rows($template, [['type' => 'email_text', 'text' => 'Left column']], $palette),
        $compiler->rows($template, [['type' => 'email_button', 'label' => 'Right button', 'url' => 'https://example.com/right']], $palette),
    ]);

    return $compiler->document($template, $row, $palette, 'Two columns', 'Two columns');
}

it('compiles the wrapper with every block to its golden file', function (): void {
    $email = new EmailCompiler()->compile(newsletterTemplate(), everyBlock(), EmailPalette::fromConfig(null), 'The spring update is here', 'Spring update');

    expectGolden('wrapper', $email->html);
});

it('compiles the button to its golden file', function (): void {
    $email = new EmailCompiler()->compile(newsletterTemplate(), [['type' => 'email_button', 'label' => 'Register', 'url' => 'https://example.com/register']], EmailPalette::fromConfig(null));

    expectGolden('button', $email->html);
});

it('compiles a two-column row to its golden file', function (): void {
    expectGolden('two-column', twoColumnEmail()->html);
});

it('wraps the container and every column set in a ghost table for Outlook', function (): void {
    $html = twoColumnEmail()->html;

    // One ghost table for the container and one for the column row, each opened and closed
    expect(substr_count($html, '<!--[if mso]><table role="presentation"'))->toBe(2)
        ->and(substr_count($html, '<!--[if mso]></td></tr></table><![endif]-->'))->toBe(2)
        ->and(substr_count($html, '<!--[if mso]></td><td width="300" valign="top"><![endif]-->'))->toBe(1)
        ->and(substr_count($html, 'class="aeb-column"'))->toBe(2);
});

it('renders the button as a table-cell link with no background image', function (): void {
    $html = new EmailCompiler()->compile(newsletterTemplate(), [['type' => 'email_button', 'label' => 'Go', 'url' => 'https://example.com/']], EmailPalette::fromConfig(null))->html;

    expect($html)->toMatch('#<td class="aeb-button-cell" align="center" bgcolor="\#1d4ed8"[^>]*>\s*<a class="aeb-button-link" href="https://example.com/"#')
        ->and($html)->not->toContain('background-image')
        ->and($html)->not->toContain('background=')
        ->and($html)->not->toContain('v:roundrect');
});

it('carries the color-scheme meta tags and the dark-mode style block in the head', function (): void {
    $html = new EmailCompiler()->compile(newsletterTemplate(), everyBlock(), EmailPalette::fromConfig(null))->html;
    $head = (string) strstr($html, '</head>', true);

    expect($head)->toContain('<meta name="color-scheme" content="light dark">')
        ->and($head)->toContain('<meta name="supported-color-schemes" content="light dark">')
        ->and($head)->toContain('@media (prefers-color-scheme: dark)')
        ->and($head)->toContain('.aeb-text, .aeb-image, .aeb-logo { color: #e4e4e7 !important; }')
        ->and($head)->toContain('<meta name="viewport" content="width=device-width, initial-scale=1">')
        ->and($html)->toContain('<html lang="en" dir="ltr"');
});

it('gives every element with a class an inline style, so nothing is lost when a client strips the head', function (): void {
    $classed = emailElements(parsedEmail(new EmailCompiler()->compile(newsletterTemplate(), everyBlock(), EmailPalette::fromConfig(null), 'Preview')->html), '//*[@class]');

    // Collect each classed element whose style is missing or empty
    $unstyled = [];
    foreach ($classed as $element) {
        if (trim($element->getAttribute('style')) === '') {
            $unstyled[] = $element->tagName.'.'.$element->getAttribute('class');
        }
    }

    expect(count($classed))->toBeGreaterThan(10)
        ->and($unstyled)->toBe([]);

    // Each class rule's own properties reach its element, not only a hand-written style
    $style = fn (string $class): string => implode(' ', array_map(
        fn (DOMElement $element): string => $element->getAttribute('style'),
        array_filter($classed, fn (DOMElement $element): bool => in_array($class, explode(' ', $element->getAttribute('class')), true)),
    ));
    expect($style('aeb-divider'))->toContain('border-top: 1px solid #d4d4d8')
        ->and($style('aeb-text'))->toContain('color: #1f2937')
        ->and($style('aeb-heading'))->toContain('font-family: Arial')
        ->and($style('aeb-button-link'))->toContain('border: 12px solid #1d4ed8')
        ->and($style('aeb-image'))->toContain('display: block')
        ->and($style('aeb-surface'))->toContain('background-color: #ffffff');
});

it('writes each palette value inline, and keeps only media queries in the head', function (): void {
    $palette = EmailPalette::fromConfig(['light' => ['text' => '#000000']]);
    $html = new EmailCompiler()->compile(newsletterTemplate(), [['type' => 'email_text', 'text' => 'Hi']], $palette)->html;
    $style = (string) preg_replace('#\A.*<style>(.*)</style>.*\z#s', '$1', $html);

    expect($html)->toContain('class="aeb-cell aeb-text" style="padding: 0 32px; overflow-wrap: anywhere; word-break: break-word; color: #000000;')
        ->and(trim((string) preg_replace('/@media[^{]*\{(?:[^{}]|\{[^{}]*\})*\}/', '', $style)))->toBe(':root { color-scheme: light dark; supported-color-schemes: light dark; }');
});

it('gives the alternative text of a blocked image the text color and font, in light and in dark mode', function (): void {
    $compiler = new EmailCompiler;
    $palette = EmailPalette::fromConfig(null);
    $header = $compiler->header(new BrandValues(siteName: 'Example Health', logoUrl: 'https://example.com/logo.png', logoAlt: 'A blue tree'), $palette);
    $image = $compiler->rows(newsletterTemplate(), [['type' => 'email_image', 'url' => 'https://example.com/a.png', 'alt' => 'A photo']], $palette);
    $html = $compiler->document(newsletterTemplate(), $header.$image, $palette)->html;

    foreach (['aeb-logo', 'aeb-image'] as $class) {
        expect(preg_match('/<img class="'.$class.'"[^>]*style="([^"]*)"/', $html, $match))->toBe(1)
            ->and($match[1] ?? '')->toContain('color: #1f2937;')
            ->and($match[1] ?? '')->toContain('font-family: Arial, Helvetica, sans-serif;');
    }

    expect($html)->toContain('.aeb-text, .aeb-image, .aeb-logo { color: #e4e4e7 !important; }');
});

it('measures the compiled size in bytes', function (): void {
    $email = new EmailCompiler()->compile(newsletterTemplate(), everyBlock(), EmailPalette::fromConfig(null), 'Café news');

    expect($email->bytes)->toBe(strlen($email->html))
        ->and($email->bytes)->toBeGreaterThan(mb_strlen($email->html))
        ->and($email->nearsClipping())->toBeFalse();
});

it('reports a message near the clip size', function (int $bytes, bool $near): void {
    expect(new CompiledEmail(str_repeat('a', $bytes))->nearsClipping())->toBe($near);
})->with([
    'just under the warning share' => [94_002, false],
    'at the warning share' => [94_003, true],
    'past the clip size' => [CompiledEmail::CLIP_BYTES + 1, true],
]);

it('escapes every text value', function (): void {
    $html = new EmailCompiler()->compile(newsletterTemplate(), [
        ['type' => 'email_heading', 'text' => '<script>x</script>', 'level' => 'h2'],
        ['type' => 'email_button', 'label' => '"><b>', 'url' => 'https://example.com/"onmouseover="x'],
        ['type' => 'email_image', 'url' => 'https://example.com/a.png', 'alt' => '"><i>'],
    ], EmailPalette::fromConfig(null), '<b>preview</b>', '<b>title</b>')->html;

    // Read the attributes as a parser does
    $xpath = parsedEmail($html);
    $link = emailElements($xpath, '//a[@class="aeb-button-link"]')[0] ?? null;
    $image = emailElements($xpath, '//img[@class="aeb-image"]')[0] ?? null;

    expect($html)->not->toContain('<script>')
        ->and($html)->not->toContain('<b>')
        ->and($html)->not->toContain('<i>')
        ->and($html)->toContain('&lt;script&gt;x&lt;/script&gt;')
        ->and(emailElements($xpath, '//*[@onmouseover]'))->toBe([])
        ->and($link?->getAttribute('href'))->toBe('https://example.com/"onmouseover="x')
        ->and($image?->getAttribute('alt'))->toBe('"><i>');
});

it('falls back to h2 for an unknown heading level, and bounds the spacer', function (): void {
    $html = new EmailCompiler()->compile(newsletterTemplate(), [
        ['type' => 'email_heading', 'text' => 'Title', 'level' => 'script'],
        ['type' => 'email_spacer', 'height' => 5000],
        ['type' => 'email_spacer', 'height' => -10],
    ], EmailPalette::fromConfig(null))->html;

    expect($html)->toContain('<h2 class="aeb-heading aeb-heading-h2"')
        ->and($html)->toContain('<td height="200"')
        ->and($html)->toContain('<td height="0"');
});

it('refuses a block the template does not allow, naming it', function (): void {
    $template = new EmailTemplate('memo', 'Memo', 'aether-email-builder::email.layouts.newsletter', ['email_text'], 'default');

    new EmailCompiler()->compile($template, [['type' => 'email_text', 'text' => 'Hi'], ['type' => 'email_spacer']], EmailPalette::fromConfig(null));
})->throws(InvalidArgumentException::class, "Block 1 is the set 'email_spacer', which the email template 'memo' does not allow.");

it('refuses an address that is not an absolute web or mail address', function (array $block): void {
    expect(fn (): string => new EmailCompiler()->compile(newsletterTemplate(), [$block], EmailPalette::fromConfig(null))->html)
        ->toThrow(InvalidArgumentException::class, 'is not an absolute');
})->with([
    'a script link on a button' => [['type' => 'email_button', 'label' => 'Go', 'url' => 'javascript:alert(1)']],
    'a script link in capitals' => [['type' => 'email_button', 'label' => 'Go', 'url' => 'JavaScript:alert(1)']],
    'a script link behind a leading space' => [['type' => 'email_button', 'label' => 'Go', 'url' => ' javascript:alert(1)']],
    'a relative link' => [['type' => 'email_button', 'label' => 'Go', 'url' => '/events']],
    'no link' => [['type' => 'email_button', 'label' => 'Go']],
    'a data image' => [['type' => 'email_image', 'url' => 'data:image/png;base64,AAAA', 'alt' => 'x']],
    'a mail address as an image' => [['type' => 'email_image', 'url' => 'mailto:a@example.com', 'alt' => 'x']],
]);

it('keeps a web or mail address as given', function (string $url): void {
    $html = new EmailCompiler()->compile(newsletterTemplate(), [['type' => 'email_button', 'label' => 'Go', 'url' => $url]], EmailPalette::fromConfig(null))->html;

    expect($html)->toContain('href="'.e($url).'"');
})->with(['https://example.com/a?b=1', 'HTTP://example.com/', 'mailto:events@example.com']);

it('refuses a template whose layout view does not exist, naming it', function (): void {
    $template = new EmailTemplate('memo', 'Memo', 'aether-email-builder::email.layouts.missing', ['email_text'], 'default');

    new EmailCompiler()->compile($template, [['type' => 'email_text', 'text' => 'Hi']], EmailPalette::fromConfig(null));
})->throws(InvalidArgumentException::class, "The email view 'aether-email-builder::email.layouts.missing' does not exist.");

it('refuses a malformed language tag', function (): void {
    new EmailCompiler()->compile(newsletterTemplate(), [], EmailPalette::fromConfig(null), lang: 'en" onload="x');
})->throws(InvalidArgumentException::class, 'is not a language tag');

it('refuses a column row with no column', function (): void {
    new EmailCompiler()->columns([]);
})->throws(InvalidArgumentException::class, 'at least one column');

it('puts back a link whose whole address decodes to a placeholder, and nothing else', function (): void {
    $u = rawurlencode('[unsubscribe]');
    $w = rawurlencode('[webversion]');
    $html = "<a href=\"{$u}\">a</a><A HREF=\"{$w}\">b</A><a href=\"https://e.org/{$u}\">c</a><a href=\"{$u}?x=1\">d</a><a href=\"%5Bother%5D\">e</a><a data-href=\"{$u}\">f</a><a href=\"%5Ba&amp;b%5D\">g</a>";

    expect(EmailCompiler::restorePlaceholders($html, ['[unsubscribe]', '[webversion]', '[a&b]']))->toBe(
        "<a href=\"[unsubscribe]\">a</a><A HREF=\"[webversion]\">b</A><a href=\"https://e.org/{$u}\">c</a><a href=\"{$u}?x=1\">d</a><a href=\"%5Bother%5D\">e</a><a data-href=\"{$u}\">f</a><a href=\"[a&amp;b]\">g</a>",
    );
});

it('leaves the document alone when there are no placeholders', function (): void {
    $html = '<a href="'.rawurlencode('[unsubscribe]').'">a</a>';

    expect(EmailCompiler::restorePlaceholders($html, []))->toBe($html);
});
