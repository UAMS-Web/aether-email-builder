<?php

declare(strict_types=1);

use Statamic\Assets\Asset as AssetObject;
use Statamic\Assets\AssetContainer as ContainerObject;
use Statamic\Auth\File\User as UserObject;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Fieldset;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fieldset as FieldsetObject;
use Statamic\Fields\Fieldtype;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\EmailSets;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * Make the host hold two asset containers, `email` and `media`, so an asset field naming none cannot choose.
 */
function imageContainersOnHost(): void
{
    $containers = collect(['email', 'media'])->mapWithKeys(function (string $handle): array {
        $container = AssetContainer::make($handle);
        if (! $container instanceof ContainerObject) {
            throw new RuntimeException('Statamic made no asset container.');
        }

        $container->disk('local');

        return [$handle => $container];
    });

    $mock = AssetContainer::partialMock();
    $mock->shouldReceive('all')->andReturn($containers->values());
    foreach ($containers as $handle => $container) {
        $mock->shouldReceive('find')->with($handle)->andReturn($container);
        $mock->shouldReceive('findByHandle')->with($handle)->andReturn($container);
    }
}

/**
 * The meta the email content field preloads for a field on an entry's blueprint.
 *
 * @return array<mixed>
 */
function imagePreload(): array
{
    $parent = new class
    {
        public function blueprint(): Blueprint
        {
            $blueprint = new Blueprint;
            $blueprint->setHandle('newsletter');
            $blueprint->setNamespace('collections.campaigns');

            return $blueprint;
        }
    };
    $field = new Field('email_builder', ['type' => 'aether_email_content']);
    $field->setParent($parent);
    $field->setValue([]);

    $fieldtype = $field->fieldtype();
    if (! $fieldtype instanceof Fieldtype) {
        throw new RuntimeException('The fieldtype is not registered.');
    }

    $meta = $fieldtype->preload();
    if (! is_array($meta)) {
        throw new RuntimeException('The fieldtype preloads no meta.');
    }

    return $meta;
}

/**
 * The image set's fields, by handle, as its fieldset now holds them.
 *
 * @return array<string, array<mixed>>
 */
function imageSetFields(): array
{
    $fieldset = Fieldset::find(EmailSets::fieldset('email_image'));
    if (! $fieldset instanceof FieldsetObject) {
        throw new RuntimeException('The image fieldset does not exist.');
    }

    $fields = [];
    $contents = $fieldset->contents()['fields'] ?? [];
    foreach (is_array($contents) ? $contents : [] as $field) {
        if (is_array($field) && is_string($field['handle'] ?? null) && is_array($field['field'] ?? null)) {
            $fields[$field['handle']] = $field['field'];
        }
    }

    return $fields;
}

it('keeps the image URL field when no container is named, and the field loads on a host with two containers', function (): void {
    imageContainersOnHost();

    expect(array_keys(imageSetFields()))->toBe(['url', 'alt'])
        ->and(imagePreload())->toHaveKey('new');
});

it('fails to load an asset field naming no container on a host with two, which is why the URL field stays', function (): void {
    imageContainersOnHost();
    $fieldset = Fieldset::find(EmailSets::fieldset('email_image'));
    if (! $fieldset instanceof FieldsetObject) {
        throw new RuntimeException('The image fieldset does not exist.');
    }

    $fieldset->setContents(['fields' => [['handle' => 'asset', 'field' => ['type' => 'assets', 'max_files' => 1]]]]);

    expect(fn (): array => imagePreload())->toThrow(Exception::class);
});

it('offers an asset picker on the named container, and the field still loads on a host with two containers', function (): void {
    imageContainersOnHost();
    app(EmailSets::class)->useImageContainer('email');

    // The asset field reads the signed-in user's permissions, as it does in the Control Panel
    $user = User::make();
    if (! $user instanceof UserObject) {
        throw new RuntimeException('Statamic made no user.');
    }

    $user->id('aeb-images');
    $user->email('aeb-images@example.test');
    $user->makeSuper();

    test()->actingAs($user);

    $fields = imageSetFields();
    expect(array_keys($fields))->toBe(['asset', 'alt'])
        ->and($fields['asset']['type'] ?? null)->toBe('assets')
        ->and($fields['asset']['container'] ?? null)->toBe('email')
        ->and($fields['asset']['max_files'] ?? null)->toBe(1)
        ->and(imagePreload())->toHaveKey('new');
});

it('refuses an image container setting that is not a handle', function (mixed $config): void {
    expect(fn () => app(EmailSets::class)->useImageContainer($config))
        ->toThrow(InvalidArgumentException::class, 'The `aether-email-builder.email_blocks.image_container` config is not an asset container handle.');
})->with(['a list' => [['email', 'media']], 'two words' => ['two words'], 'a number' => [5]]);

it('compiles a picked asset to its public address, and refuses one that is gone or has none', function (): void {
    config(['aether-email-builder.email_blocks.image_container' => 'email']);
    $public = Mockery::mock(AssetObject::class);
    $public->shouldReceive('absoluteUrl')->andReturn('https://cdn.example.org/email/hero.jpg');
    $private = Mockery::mock(AssetObject::class);
    $private->shouldReceive('absoluteUrl')->andReturn(null);
    $assets = Asset::partialMock();
    $assets->shouldReceive('find')->with('email::hero.jpg')->andReturn($public);
    $assets->shouldReceive('find')->with('email::gone.jpg')->andReturn(null);
    $assets->shouldReceive('find')->with('private::x.jpg')->andReturn($private);

    $image = fn (string $path): array => ['type' => 'email_image', 'asset' => $path, 'alt' => 'The clinic'];

    expect(CampaignCompiler::blocks([$image('hero.jpg')])[0]['url'] ?? null)->toBe('https://cdn.example.org/email/hero.jpg')
        ->and(CampaignCompiler::blocks([['type' => 'email_image', 'url' => 'https://example.org/a.png', 'alt' => 'A']])[0]['url'] ?? null)->toBe('https://example.org/a.png')
        ->and(fn (): array => CampaignCompiler::blocks([['type' => 'email_heading', 'text' => 'Hi'], $image('gone.jpg')]))->toThrow(InvalidArgumentException::class, "Block 1, an image, uses the asset 'email::gone.jpg', which no longer exists.")
        ->and(fn (): array => CampaignCompiler::blocks([$image('private::x.jpg')]))->toThrow(InvalidArgumentException::class, "Block 0, an image, uses the asset 'private::x.jpg', whose container has no public address.");
});

it('reads the image container from the config when the add-on boots', function (): void {
    config(['aether-email-builder.email_blocks.image_container' => 'email']);
    $provider = app()->getProvider(ServiceProvider::class);
    if (! $provider instanceof ServiceProvider) {
        throw new RuntimeException('The add-on provider is not registered.');
    }

    $provider->bootAddon();

    expect(imageSetFields()['asset']['container'] ?? null)->toBe('email');
});
