<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Glide\Signatures\SignatureFactory;
use Statamic\Assets\Asset as AssetObject;
use Statamic\Assets\AssetContainer as ContainerObject;
use Statamic\Auth\File\User as UserObject;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Config;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Fields;
use Statamic\Fields\Validator as FieldsValidator;
use Statamic\Sites\Site as SiteObject;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignSource;
use UAMSWeb\Aether\EmailBuilder\Compiler\EmailCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\EmailPalette;
use UAMSWeb\Aether\EmailBuilder\Compiler\PlainText;
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\Rules\AltText;
use UAMSWeb\Aether\EmailBuilder\Preflight\Rules\GenericRules;
use UAMSWeb\Aether\EmailBuilder\Preflight\Rules\ImageWeight;
use UAMSWeb\Aether\EmailBuilder\Rules\ImageInContainer;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;

/**
 * A PNG of a given size, drawn with GD.
 *
 * @param  int<1, max>  $width  The width in pixels.
 * @param  int<1, max>  $height  The height in pixels.
 */
function emailImagePng(int $width, int $height): string
{
    $image = imagecreatetruecolor($width, $height);
    if ($image === false) {
        throw new RuntimeException('GD made no image.');
    }

    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * A 1x1 GIF with the given number of frames.
 *
 * @param  int  $frames  How many frames it holds.
 */
function emailImageGif(int $frames): string
{
    $frame = "\x21\xF9\x04\x00\x0A\x00\x00\x00".'' // the graphic control extension
        ."\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00" // the image descriptor
        ."\x02\x02\x44\x01\x00"; // the image data

    return "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF".str_repeat($frame, $frames)."\x3B";
}

/**
 * Put the email images container `email` on a fake disk holding the given files, and name it in the config.
 *
 * @param  array<string, string>  $files  The files by path.
 * @param  bool  $public  Whether the disk has a public URL.
 */
function emailImagesContainer(array $files, bool $public = true): ContainerObject
{
    $disk = 'aeb-images-'.uniqid();
    Storage::fake($disk, $public ? ['url' => 'https://cdn.example.org/email'] : []);
    foreach ($files as $path => $contents) {
        Storage::disk($disk)->put($path, $contents);
    }

    $container = AssetContainer::make('email');
    if (! $container instanceof ContainerObject) {
        throw new RuntimeException('Statamic made no asset container.');
    }

    $container->disk($disk);
    $containers = AssetContainer::partialMock();
    $containers->shouldReceive('find')->andReturnUsing(fn (mixed $handle): ?ContainerObject => $handle === 'email' ? $container : null);
    $containers->shouldReceive('findByHandle')->andReturnUsing(fn (mixed $handle): ?ContainerObject => $handle === 'email' ? $container : null);
    $containers->shouldReceive('all')->andReturn(collect([$container]));

    $assets = Asset::partialMock();
    $assets->shouldReceive('find')->andReturnUsing(function (mixed $id) use ($container, $files): ?AssetObject {
        // Find a file by its path whatever container the id names, so only the rule can refuse another container
        $path = is_string($id) && str_contains($id, '::') ? substr($id, (int) strpos($id, '::') + 2) : null;
        if ($path === null || ! array_key_exists($path, $files)) {
            return null;
        }

        $asset = new AssetObject;
        $asset->container($container);
        $asset->path($path);

        return $asset;
    });

    config(['aether-email-builder.email_blocks.image_container' => 'email']);

    return $container;
}

/**
 * The newsletter template.
 */
function emailImagesTemplate(): EmailTemplate
{
    $template = app(EmailTemplateRegistry::class)->find('newsletter');
    if (! $template instanceof EmailTemplate) {
        throw new RuntimeException('The newsletter template is not registered.');
    }

    return $template;
}

/**
 * The image block's compiled row.
 *
 * @param  array<string, mixed>  $block  The block, as the campaign compiler gives it.
 */
function emailImageRow(array $block): string
{
    return new EmailCompiler()->rows(emailImagesTemplate(), [$block], EmailPalette::fromConfig(null));
}

/**
 * The image block for a picked asset.
 *
 * @param  string  $path  The asset's path in the container.
 * @return array<string, mixed>
 */
function emailImageBlock(string $path): array
{
    return ['type' => 'email_image', 'asset' => $path, 'alt' => 'The new clinic'];
}

it('resizes a wide image to the column width on the sending site, with a 2x source, and writes its size', function (): void {
    emailImagesContainer(['hero.png' => emailImagePng(1600, 800)]);

    $block = CampaignCompiler::blocks([emailImageBlock('hero.png')], 'https://sender.example.org/')[0];
    $row = emailImageRow($block);

    expect($block['url'])->toBeString()->toStartWith('https://sender.example.org/img/')->toContain('w=536')->toContain('fit=max')
        ->and($block['srcset'])->toBeString()->toStartWith('https://sender.example.org/img/')->toContain('w=1072')->toContain('fit=max')
        ->and($block['width'])->toBe(536)
        ->and($block['height'])->toBe(268)
        ->and($row)->toContain('src="'.e(is_string($block['url']) ? $block['url'] : '').'"')
        ->and($row)->toContain('srcset="'.e(is_string($block['srcset']) ? $block['srcset'] : '').' 2x"')
        ->and($row)->toContain('alt="The new clinic" width="536" height="268" border="0"')
        ->and($row)->toContain('class="aeb-image"')
        ->and($row)->toContain('style="width: 100%; max-width: 536px;"');
});

it('shows a narrow image at its own width, with no 2x source it cannot give', function (): void {
    emailImagesContainer(['small.png' => emailImagePng(200, 100)]);

    $block = CampaignCompiler::blocks([emailImageBlock('small.png')], 'https://sender.example.org')[0];

    expect($block['url'])->toBeString()->toContain('w=200')->toContain('fit=max')
        ->and($block['srcset'])->toBeNull()
        ->and($block['width'])->toBe(200)
        ->and($block['height'])->toBe(100)
        ->and(emailImageRow($block))->not->toContain('srcset=')
        ->and(emailImageRow($block))->toContain('width="200" height="100"');
});

it('sends an animated GIF as uploaded, at its public address, and marks it animated', function (): void {
    emailImagesContainer(['wave.gif' => emailImageGif(2), 'still.gif' => emailImageGif(1)]);

    $blocks = CampaignCompiler::blocks([emailImageBlock('wave.gif'), emailImageBlock('still.gif')], 'https://sender.example.org');

    expect($blocks[0]['url'])->toBe('https://cdn.example.org/email/wave.gif')
        ->and($blocks[0]['srcset'])->toBeNull()
        ->and($blocks[0]['asset_animated'])->toBeTrue()
        ->and($blocks[0]['asset_bytes'])->toBe(strlen(emailImageGif(2)))
        ->and($blocks[1]['asset_animated'])->toBeFalse()
        ->and($blocks[1]['url'])->toBe('https://cdn.example.org/email/still.gif');
});

it('refuses an animated GIF in a container with no public URL, naming the container', function (): void {
    emailImagesContainer(['wave.gif' => emailImageGif(2)], public: false);

    expect(fn (): array => CampaignCompiler::blocks([emailImageBlock('wave.gif')], 'https://sender.example.org'))
        ->toThrow(InvalidArgumentException::class, "Block 0, an image, uses 'wave.gif' in the asset container 'email', which has no public URL. Give the container a public URL, or name one that has.");
});

it('writes an empty alternative text for a decorative image, and leaves it out of the text part', function (): void {
    $block = ['type' => 'email_image', 'url' => 'https://example.org/rule.png', 'alt' => 'Ignored', 'decorative' => true];

    $alt = new AltText()->check(new PreflightCampaign(new CampaignSource(emailImagesTemplate(), [[...$block, 'alt' => ''], [...$block, 'decorative' => false, 'alt' => '']], new BrandValues(siteName: 'Example Health'), 'Subject')));

    expect(array_map(fn (Finding $finding): string => $finding->message, $alt))->toBe(['Block 1, an image, has no alternative text. Describe what the image shows, or mark it decorative if it adds nothing a reader needs.'])
        ->and(emailImageRow($block))->toContain('alt="" width="536" border="0"')
        ->and(PlainText::body([$block]))->not->toContain('Ignored')
        ->and(fn (): string => emailImageRow(['type' => 'email_image', 'url' => 'https://example.org/a.png', 'alt' => '']))->toThrow(InvalidArgumentException::class, 'Block 0, an image, has no alternative text.')
        ->and(emailImageRow(['type' => 'email_image', 'url' => 'https://example.org/a.png', 'alt' => '', 'decorative' => true]))->toContain('alt=""');
});

it('refuses an image from outside the container, or one no longer in it, and accepts one in it', function (): void {
    emailImagesContainer(['hero.png' => emailImagePng(10, 10)]);
    $messages = function (mixed $value): array {
        $failed = [];
        new ImageInContainer()->validate('asset', $value, function (string $message) use (&$failed): void {
            $failed[] = $message;
        });

        return $failed;
    };

    expect($messages(['email::hero.png']))->toBe([])
        ->and($messages([]))->toBe([])
        ->and($messages(['media::hero.png']))->toBe(["The image 'media::hero.png' is not in the email images container 'email'. Pick an image from that container."])
        ->and($messages(['email::gone.png']))->toBe(["The image 'email::gone.png' is not in the email images container 'email'. Pick an image from that container."]);
});

it('warns about an image heavier than its limit, naming the asset and its size, with a separate limit for an animated one', function (): void {
    /** @return array<string, mixed> */
    $image = fn (int $bytes, bool $animated): array => ['type' => 'email_image', 'url' => 'https://example.org/a.png', 'alt' => 'A', 'asset_id' => 'email::photo.jpg', 'asset_bytes' => $bytes, 'asset_animated' => $animated];
    $rule = new ImageWeight(1000, 5000);
    $findings = function (array $block) use ($rule): array {
        /** @var array<string, mixed> $block */
        $campaign = new PreflightCampaign(new CampaignSource(emailImagesTemplate(), [$block], new BrandValues(siteName: 'Example Health'), 'Subject'));

        return array_map(fn (Finding $finding): string => $finding->severity->value.': '.$finding->message, $rule->check($campaign));
    };

    expect($findings($image(1000, false)))->toBe([])
        ->and($findings($image(1001, false)))->toBe(["warning: Block 0, an image, uses 'email::photo.jpg', which is 1,001 bytes, over the 1,000 byte limit. Use a smaller file, so the email loads quickly on a phone."])
        ->and($findings($image(4000, true)))->toBe([])
        ->and($findings($image(6000, true)))->toBe(["warning: Block 0, an animated image, uses 'email::photo.jpg', which is 6,000 bytes, over the 5,000 byte limit. Use a smaller file, so the email loads quickly on a phone."])
        ->and($findings(['type' => 'email_image', 'url' => 'https://example.org/a.png', 'alt' => 'A']))->toBe([]);
});

it('reads the image limits from the preflight config, and refuses one that is not a positive whole number', function (): void {
    $pack = GenericRules::fromConfig(['image_max_bytes' => 10, 'animated_image_max_bytes' => 20]);
    $weight = array_values(array_filter($pack->rules(), fn (PreflightRule $rule): bool => $rule instanceof ImageWeight));

    $heavy = ['type' => 'email_image', 'url' => 'https://example.org/a.png', 'alt' => 'A', 'asset_id' => 'email::a.png', 'asset_bytes' => 15, 'asset_animated' => false];
    $campaign = new PreflightCampaign(new CampaignSource(emailImagesTemplate(), [$heavy, [...$heavy, 'asset_animated' => true]], new BrandValues(siteName: 'Example Health'), 'Subject'));

    expect($weight)->toHaveCount(1)
        ->and(array_map(fn (Finding $finding): string => $finding->message, $weight[0]->check($campaign)))->toBe(["Block 0, an image, uses 'email::a.png', which is 15 bytes, over the 10 byte limit. Use a smaller file, so the email loads quickly on a phone."])
        ->and(fn (): GenericRules => GenericRules::fromConfig(['image_max_bytes' => 0]))->toThrow(InvalidArgumentException::class, '`aether-email-builder.preflight.image_max_bytes` config is not a positive whole number');
});

it('puts a resized image under the sending site, where its signature checks, when another site is current', function (): void {
    Site::setSites([
        'en' => ['name' => 'English', 'url' => 'https://a.example.org/en/', 'locale' => 'en_US'],
        'news' => ['name' => 'News', 'url' => 'https://b.example.org/news/', 'locale' => 'en_US'],
    ]);
    emailImagesContainer(['hero.png' => emailImagePng(1600, 800)]);
    $news = Site::get('news');
    $origin = $news instanceof SiteObject ? $news->absoluteUrl() : null;

    $url = CampaignCompiler::blocks([emailImageBlock('hero.png')], is_string($origin) ? $origin : null)[0]['url'];
    expect($url)->toBeString()->toStartWith('https://b.example.org/news/img/asset/')->not->toContain('/en/');

    // Check it as the Glide controller does, on the sending site
    $parts = parse_url(is_string($url) ? $url : '');
    parse_str(is_array($parts) ? ($parts['query'] ?? '') : '', $query);
    /** @var array<string, string> $query */
    $path = Str::after(is_array($parts) ? 'https://b.example.org'.($parts['path'] ?? '') : '', is_string($origin) ? $origin : '');
    SignatureFactory::create(Config::getAppKey())->validateRequest($path, $query);
});

it('marks a looping GIF animated by its NETSCAPE2.0 extension, though its later frames have no frame control block', function (): void {
    $gif = emailImageGif(1);
    $looping = substr($gif, 0, 19)."\x21\xFF\x0B".'NETSCAPE2.0'."\x03\x01\x00\x00\x00".substr($gif, 19);
    emailImagesContainer(['loop.gif' => $looping]);

    expect(CampaignCompiler::blocks([emailImageBlock('loop.gif')], 'https://sender.example.org')[0]['asset_animated'])->toBeTrue();
});

it('refuses a file in the container that is not a JPEG, PNG or GIF when the image is saved', function (): void {
    emailImagesContainer(['photo.png' => emailImagePng(10, 10), 'logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>', 'menu.pdf' => "%PDF-1.4\n%%EOF\n"]);
    $user = User::make();
    if (! $user instanceof UserObject) {
        throw new RuntimeException('Statamic made no user.');
    }

    $user->id('aeb-email-images');
    $user->email('aeb-email-images@example.test');
    $user->makeSuper();

    test()->actingAs($user);
    $errors = function (string $path): array {
        $blueprint = new Blueprint;
        $blueprint->setHandle('campaign');
        $blueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [['handle' => 'email_builder', 'field' => ['type' => 'aether_email_content']]]]]]]]);

        $node = ['type' => 'set', 'attrs' => ['id' => 'set-image', 'values' => ['type' => 'email_image', 'asset' => ["email::{$path}"], 'alt' => 'A']]];
        $filled = $blueprint->fields()->addValues(['email_builder' => [$node]]);
        $validator = $filled instanceof Fields ? $filled->validator() : null;
        if (! $validator instanceof FieldsValidator) {
            throw new RuntimeException('The blueprint gave no validator.');
        }

        try {
            $validator->validate();
        } catch (ValidationException $validationException) {
            return $validationException->errors();
        }

        return [];
    };

    expect($errors('photo.png'))->toBe([])
        ->and($errors('logo.svg'))->toBe(['email_builder.0.attrs.values.asset' => ['The Image field must be a file of type: jpg, jpeg, png, gif.']])
        ->and($errors('menu.pdf'))->toBe(['email_builder.0.attrs.values.asset' => ['The Image field must be a file of type: jpg, jpeg, png, gif.']]);
});
