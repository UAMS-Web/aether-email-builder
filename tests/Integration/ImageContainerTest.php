<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Statamic\Assets\Asset as AssetObject;
use Statamic\Assets\AssetContainer as ContainerObject;
use Statamic\Auth\File\User as UserObject;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Fieldset;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fields\Fieldset as FieldsetObject;
use Statamic\Fields\Fieldtype;
use Statamic\Fields\Validator;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\EmailSets;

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
    $mock->shouldReceive('find')->andReturnUsing(fn (mixed $handle): ?ContainerObject => is_string($handle) ? $containers->get($handle) : null);
    $mock->shouldReceive('findByHandle')->andReturnUsing(fn (mixed $handle): ?ContainerObject => is_string($handle) ? $containers->get($handle) : null);
}

/**
 * Sign in a super user, as the Control Panel has one when an asset field loads.
 */
function imageEditorSignedIn(): void
{
    $user = User::make();
    if (! $user instanceof UserObject) {
        throw new RuntimeException('Statamic made no user.');
    }

    $user->id('aeb-images');
    $user->email('aeb-images@example.test');
    $user->makeSuper();

    test()->actingAs($user);
}

/**
 * The email content field, on an entry's blueprint.
 */
function imageContentField(): Field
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

    return $field;
}

/**
 * The meta the email content field preloads.
 *
 * @return array<mixed>
 */
function imagePreload(): array
{
    $fieldtype = imageContentField()->fieldtype();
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
 * The image set's fields, by handle, as the email content field offers them.
 *
 * @return array<string, array<mixed>>
 */
function imageSetFields(): array
{
    $fieldtype = imageContentField()->fieldtype();
    $groups = $fieldtype instanceof Fieldtype ? $fieldtype->config('sets') : null;
    $set = null;
    foreach (is_array($groups) ? $groups : [] as $group) {
        $set = is_array($group) && is_array($group['sets'] ?? null) && is_array($group['sets']['email_image'] ?? null) ? $group['sets']['email_image'] : $set;
    }

    if (! is_array($set)) {
        throw new RuntimeException('The field offers no image set.');
    }

    // Read the fields an imported fieldset gives, or the fields written inline
    $configs = is_array($set['fields'] ?? null) ? $set['fields'] : [];
    $fields = [];
    foreach (new Fields($configs)->all() as $handle => $field) {
        if ($field instanceof Field) {
            $fields[(string) $handle] = $field->config();
        }
    }

    return $fields;
}

/**
 * The image fieldset as Statamic keeps it.
 */
function imageFieldset(): FieldsetObject
{
    $fieldset = Fieldset::find(EmailSets::fieldset('email_image'));
    if (! $fieldset instanceof FieldsetObject) {
        throw new RuntimeException('The image fieldset does not exist.');
    }

    return $fieldset;
}

/**
 * The validation messages for one saved image block, by key, as a Control Panel save gives them.
 *
 * @param  array<string, mixed>  $values  The image set's values.
 * @return array<mixed> The messages, empty when the block passed.
 */
function imageBlockErrors(array $values): array
{
    $blueprint = new Blueprint;
    $blueprint->setHandle('campaign');
    $blueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
        ['handle' => 'email_builder', 'field' => ['type' => 'aether_email_content']],
    ]]]]]]);
    $node = ['type' => 'set', 'attrs' => ['id' => 'set-image', 'values' => ['type' => 'email_image', ...$values]]];
    $filled = $blueprint->fields()->addValues(['email_builder' => [$node]]);
    $validator = $filled instanceof Fields ? $filled->validator() : null;
    if (! $validator instanceof Validator) {
        throw new RuntimeException('The blueprint gave no validator.');
    }

    try {
        $validator->validate();
    } catch (ValidationException $validationException) {
        return $validationException->errors();
    }

    return [];
}

it('keeps the image URL field when no container is named, and the field loads on a host with two containers', function (): void {
    imageContainersOnHost();

    expect(array_keys(imageSetFields()))->toBe(['url', 'alt'])
        ->and(imagePreload())->toHaveKey('new');
});

it('fails to load an asset field naming no container on a host with two, which is why the URL field stays', function (): void {
    imageContainersOnHost();
    imageFieldset()->setContents(['fields' => [['handle' => 'asset', 'field' => ['type' => 'assets', 'max_files' => 1]]]]);

    expect(fn (): array => imagePreload())->toThrow(Exception::class);
});

it('offers an asset picker on the named container, and the field still loads on a host with two containers', function (): void {
    imageContainersOnHost();
    imageEditorSignedIn();
    config(['aether-email-builder.email_blocks.image_container' => 'email']);

    $fields = imageSetFields();
    expect(array_keys($fields))->toBe(['asset', 'alt'])
        ->and($fields['asset']['type'] ?? null)->toBe('assets')
        ->and($fields['asset']['container'] ?? null)->toBe('email')
        ->and($fields['asset']['max_files'] ?? null)->toBe(1)
        ->and(imagePreload())->toHaveKey('new');
});

it('leaves the fieldset Statamic keeps, and so the one the Control Panel saves, with its URL field', function (): void {
    imageContainersOnHost();
    config(['aether-email-builder.email_blocks.image_container' => 'email']);
    $before = imageFieldset()->contents();

    expect(array_keys(imageSetFields()))->toBe(['asset', 'alt'])
        ->and(imageFieldset()->contents())->toBe($before)
        ->and(array_keys(imageFieldset()->fields()->all()->all()))->toBe(['url', 'alt']);
});

it("keeps a host's own fields, in sections, and puts the asset field where the URL field was", function (): void {
    imageContainersOnHost();
    config(['aether-email-builder.email_blocks.image_container' => 'email']);
    imageFieldset()->setContents(['sections' => [
        ['display' => 'Image', 'fields' => [['handle' => 'alt', 'field' => ['type' => 'text']], ['handle' => 'url', 'field' => ['type' => 'text']]]],
        ['display' => 'More', 'fields' => [['handle' => 'caption', 'field' => ['type' => 'text']]]],
    ]]);

    expect(array_keys(imageSetFields()))->toBe(['alt', 'asset', 'caption']);
});

it('keeps the URL field and logs the setting once when it names no container, without stopping the site', function (mixed $config, string $shown): void {
    imageContainersOnHost();
    config(['aether-email-builder.email_blocks.image_container' => $config]);
    Log::shouldReceive('warning')->once()->with("The `aether-email-builder.email_blocks.image_container` config, '{$shown}', names no asset container, so the email image set keeps its image URL field. Name an existing container's handle, or set it to null.");

    expect(array_keys(imageSetFields()))->toBe(['url', 'alt'])
        ->and(app(EmailSets::class)->imageContainer())->toBeNull();
})->with([
    'a missing container' => ['newsletters', 'newsletters'],
    'two words' => ['two words', 'two words'],
    'a list' => [['email'], 'array'],
    'a number' => [5, '5'],
]);

it('saves an image with an asset or an older URL, and refuses one with neither', function (): void {
    imageContainersOnHost();
    imageEditorSignedIn();
    config(['aether-email-builder.email_blocks.image_container' => 'email']);

    expect(imageBlockErrors(['url' => 'https://example.org/a.png', 'alt' => 'A']))->toBe([])
        ->and(array_keys(imageBlockErrors(['alt' => 'A'])))->toBe(['email_builder.0.attrs.values.asset']);
});

it('compiles a picked asset to its public address, and refuses one that is gone or has none', function (): void {
    imageContainersOnHost();
    config(['aether-email-builder.email_blocks.image_container' => 'email']);
    $public = Mockery::mock(AssetObject::class);
    $public->shouldReceive('absoluteUrl')->andReturn('https://cdn.example.org/email/hero.jpg');
    $private = Mockery::mock(AssetObject::class);
    $private->shouldReceive('absoluteUrl')->andReturn(null);
    $assets = Asset::partialMock();
    $assets->shouldReceive('find')->with('email::hero.jpg')->andReturn($public);
    $assets->shouldReceive('find')->with('email::gone.jpg')->andReturn(null);
    $assets->shouldReceive('find')->with('email::private.jpg')->andReturn($private);

    $image = fn (string $path): array => ['type' => 'email_image', 'asset' => $path, 'alt' => 'The clinic'];

    expect(CampaignCompiler::blocks([$image('hero.jpg')])[0]['url'] ?? null)->toBe('https://cdn.example.org/email/hero.jpg')
        ->and(CampaignCompiler::blocks([[...$image('hero.jpg'), 'asset' => ['hero.jpg']]])[0]['url'] ?? null)->toBe('https://cdn.example.org/email/hero.jpg')
        ->and(CampaignCompiler::blocks([['type' => 'email_image', 'url' => 'https://example.org/a.png', 'alt' => 'A']])[0]['url'] ?? null)->toBe('https://example.org/a.png')
        ->and(fn (): array => CampaignCompiler::blocks([['type' => 'email_heading', 'text' => 'Hi'], $image('gone.jpg')]))->toThrow(InvalidArgumentException::class, "Block 1, an image, uses 'gone.jpg', which is not in the asset container 'email'. It was deleted or moved, or `aether-email-builder.email_blocks.image_container` changed since the campaign was saved: pick the image again.")
        ->and(fn (): array => CampaignCompiler::blocks([$image('private.jpg')]))->toThrow(InvalidArgumentException::class, "Block 0, an image, uses 'private.jpg' in the asset container 'email', which has no public URL. Give the container a public URL, or name one that has.");
});

it('compiles the URL an editor can see when the container setting is removed, ignoring an asset the block kept', function (): void {
    $assets = Asset::partialMock();
    $assets->shouldNotReceive('find');

    $block = ['type' => 'email_image', 'asset' => 'hero.jpg', 'url' => 'https://example.org/now.png', 'alt' => 'A'];

    expect(CampaignCompiler::blocks([$block])[0]['url'] ?? null)->toBe('https://example.org/now.png');
});
