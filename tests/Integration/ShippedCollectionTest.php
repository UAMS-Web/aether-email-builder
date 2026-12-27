<?php

declare(strict_types=1);

use Illuminate\Support\Collection as IlluminateCollection;
use Statamic\Contracts\Entries\Collection as CollectionContract;
use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Entries\Collection as CollectionObject;
use Statamic\Entries\Entry as EntryObject;
use Statamic\Exceptions\CollectionNotFoundException;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint as StatamicBlueprint;
use UAMSWeb\Aether\EmailBuilder\Collections\ShippedCollections;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * The add-on ships the campaign collection, so a site that requires it can author and preview a
 * campaign without creating one, and a site with its own collection of that handle keeps it.
 *
 * @command  vendor/bin/pest tests/Integration/ShippedCollectionTest.php
 */

require_once __DIR__.'/preview-helpers.php';

/**
 * A collection built in memory and never saved.
 *
 * @param  string  $handle  The handle.
 * @param  string|null  $title  The title, or null for the one made from the handle.
 */
function memoryCollection(string $handle, ?string $title = null): CollectionObject
{
    $collection = new CollectionObject;
    $collection->handle($handle);
    if ($title !== null) {
        $collection->title($title);
    }

    return $collection;
}

/**
 * A site repository holding the given collections in memory, and writing nothing.
 *
 * @param  array<string, CollectionObject>  $collections  The site's own collections, by handle.
 * @param  bool  $keyed  Whether its lists are keyed by handle, as a repository other than Statamic's may give them.
 */
function siteCollections(array $collections, bool $keyed = false): CollectionRepository
{
    return new readonly class($collections, $keyed) implements CollectionRepository
    {
        /**
         * The one list of collections handed out, as a repository that caches it hands out the same one.
         *
         * @var IlluminateCollection<array-key, CollectionObject>
         */
        private IlluminateCollection $list;

        /**
         * The one list of handles handed out.
         *
         * @var IlluminateCollection<array-key, string>
         */
        private IlluminateCollection $handleList;

        /**
         * @param  array<string, CollectionObject>  $collections  The site's own collections, by handle.
         * @param  bool  $keyed  Whether its lists are keyed by handle.
         */
        public function __construct(private array $collections, bool $keyed)
        {
            $handles = array_keys($collections);
            $this->list = collect($keyed ? $collections : array_values($collections));
            $this->handleList = collect($keyed ? array_combine($handles, $handles) : $handles);
        }

        /**
         * The collections, indexed from 0 as Statamic's own repository gives them unless keyed.
         *
         * @return IlluminateCollection<array-key, CollectionObject>
         */
        public function all(): IlluminateCollection
        {
            return $this->list;
        }

        /**
         * @param  mixed  $id  The handle.
         */
        public function find($id): ?CollectionContract
        {
            return $this->findByHandle($id);
        }

        /**
         * @param  mixed  $handle  The handle.
         */
        public function findByHandle($handle): ?CollectionContract
        {
            return is_string($handle) ? $this->collections[$handle] ?? null : null;
        }

        /**
         * @param  mixed  $mount  The entry.
         */
        public function findByMount($mount): ?CollectionContract
        {
            return $mount === 'aeb-mount' ? $this->collections['pages'] ?? null : null;
        }

        /**
         * @param  mixed  $id  The handle.
         */
        public function findOrFail($id): CollectionContract
        {
            return $this->find($id) ?? throw new CollectionNotFoundException($id);
        }

        public function make(?string $handle = null): CollectionContract
        {
            return memoryCollection((string) $handle);
        }

        /**
         * The handles, indexed from 0 as Statamic's own repository gives them unless keyed.
         *
         * @return IlluminateCollection<array-key, string>
         */
        public function handles(): IlluminateCollection
        {
            return $this->handleList;
        }

        public function handleExists(string $handle): bool
        {
            return array_key_exists($handle, $this->collections);
        }

        /**
         * The structured collections: here, the site's pages.
         *
         * @return IlluminateCollection<int, CollectionObject>
         */
        public function whereStructured(): IlluminateCollection
        {
            return collect(array_values(array_intersect_key($this->collections, ['pages' => true])));
        }

        public function additionalPreviewTargets(string $handle): string
        {
            return "targets of {$handle}";
        }
    };
}

/**
 * The shipped collections over a site repository, with the add-on's handle and definition.
 *
 * @param  array<string, CollectionObject>  $collections  The site's own collections, by handle.
 */
function shippedOver(array $collections): ShippedCollections
{
    return new ShippedCollections(siteCollections($collections), ServiceProvider::shippedCollections(...));
}

/**
 * The campaign collection the facade finds.
 */
function campaignsCollection(): CollectionObject
{
    $campaigns = Collection::findByHandle('campaigns');
    if (! $campaigns instanceof CollectionObject) {
        throw new RuntimeException('There is no campaigns collection.');
    }

    return $campaigns;
}

it('gives a site with no campaign collection one, titled Campaigns', function (): void {
    $repository = Collection::getFacadeRoot();
    $campaigns = campaignsCollection();

    expect($repository)->toBeInstanceOf(ShippedCollections::class)
        ->and(Collection::handleExists('campaigns'))->toBeTrue()
        ->and(Collection::handles()->all())->toContain('campaigns')
        ->and(Collection::all()->contains($campaigns))->toBeTrue()
        ->and($campaigns->title())->toBe('Campaigns')
        ->and(Collection::findOrFail('campaigns'))->toBe($campaigns)
        ->and(Collection::find('campaigns'))->toBe($campaigns);
});

it('gives the shipped collection the template blueprints, with the fields the compiler and the actions read', function (): void {
    $blueprint = campaignsCollection()->entryBlueprint('newsletter');
    if (! $blueprint instanceof StatamicBlueprint) {
        throw new RuntimeException('The campaigns collection has no newsletter blueprint.');
    }

    expect($blueprint->fields()->all()->keys()->all())->toContain('title', 'subject', 'preheader', 'email_builder', 'audience', 'lists', 'sender', 'send_at', 'tracking');
});

it('ships the collection under the configured handle', function (): void {
    config(['aether-email-builder.campaign_collection' => 'newsletters']);

    expect(Collection::handleExists('newsletters'))->toBeTrue()
        ->and(Collection::findByHandle('newsletters')?->handle())->toBe('newsletters')
        ->and(Collection::findByHandle('newsletters')?->title())->toBe('Newsletters')
        ->and(Collection::findByHandle('campaigns'))->toBeNull();
});

it('previews a campaign authored in the shipped collection', function (): void {
    previewAsSuper();
    config(['aether-email-builder.brand.default.postal_address' => "4301 West Markham Street\nLittle Rock, AR 72205"]);
    $entry = Entry::make();
    if (! $entry instanceof EntryObject) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id('aeb-shipped-'.bin2hex(random_bytes(6)));
    $entry->collection('campaigns');
    $entry->blueprint('newsletter');
    $entry->data(previewData());
    Entry::partialMock()->shouldReceive('find')->with($entry->id())->andReturn($entry);

    $email = (string) $this->get(previewUrl($entry, '/email'))->assertOk()->getContent();

    expect($entry->collection())->toBe(Collection::findByHandle('campaigns'))
        ->and($email)->toContain('Saved paragraph');
});

it('keeps the site own collection of the campaign handle in place of the shipped one', function (): void {
    $own = memoryCollection('campaigns', 'Our campaigns');
    $repository = shippedOver(['campaigns' => $own]);

    expect($repository->findByHandle('campaigns'))->toBe($own)
        ->and($repository->find('campaigns'))->toBe($own)
        ->and($repository->findOrFail('campaigns'))->toBe($own)
        ->and($repository->all()->all())->toBe([$own, $repository->findByHandle('campaign_lists')])
        ->and($repository->handles()->all())->toBe(['campaigns', 'campaign_lists']);
});

it('adds the shipped collections beside the other collections of the site', function (): void {
    $pages = memoryCollection('pages');
    $repository = shippedOver(['pages' => $pages]);
    $shipped = $repository->findByHandle('campaigns');
    $lists = $repository->findByHandle('campaign_lists');
    $made = $repository->make('events');

    expect($shipped instanceof CollectionObject ? $shipped->title() : null)->toBe('Campaigns')
        ->and($repository->findByHandle('campaigns'))->toBe($shipped)
        ->and($repository->findByHandle('pages'))->toBe($pages)
        ->and($repository->findByHandle('events'))->toBeNull()
        ->and($lists instanceof CollectionObject ? $lists->title() : null)->toBe('Campaign Lists')
        ->and($repository->findByHandle('campaign_lists'))->toBe($lists)
        ->and($repository->all()->all())->toBe([$pages, $shipped, $lists])
        ->and($repository->handles()->all())->toBe(['pages', 'campaigns', 'campaign_lists'])
        ->and($repository->handleExists('campaigns'))->toBeTrue()
        ->and($repository->handleExists('campaign_lists'))->toBeTrue()
        ->and($repository->handleExists('events'))->toBeFalse()
        ->and($repository->whereStructured()->all())->toBe([$pages])
        ->and($repository->findByMount('aeb-mount'))->toBe($pages)
        ->and($made instanceof CollectionObject ? $made->handle() : null)->toBe('events');
});

it('refuses a handle that no collection has', function (): void {
    shippedOver([])->findOrFail('events');
})->throws(CollectionNotFoundException::class);

it('passes any other call to the site repository', function (): void {
    expect(shippedOver([])->__call('additionalPreviewTargets', ['campaigns']))->toBe('targets of campaigns');
});

it('wraps the site repository once, however often the container resolves it', function (): void {
    $repository = app()->make(CollectionRepository::class);

    expect($repository::class)->toBe(ShippedCollections::class)
        ->and(app()->make(CollectionRepository::class))->toBe($repository);
});

it('puts the shipped collection in every site', function (): void {
    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'en' => ['name' => 'English', 'url' => '/', 'locale' => 'en_US'],
        'fr' => ['name' => 'French', 'url' => '/fr/', 'locale' => 'fr_FR'],
    ]);
    $sites = campaignsCollection()->sites();

    expect($sites instanceof IlluminateCollection ? $sites->all() : null)->toBe(['en', 'fr']);
});

it('lists no entries of the shipped collection before any is saved', function (): void {
    expect(Entry::whereCollection('campaigns')->all())->toBe([]);
});

it('lets a test mock the collection facade', function (): void {
    Collection::shouldReceive('handles')->once()->andReturn(collect(['aeb-mocked']));

    expect(Collection::handles()->all())->toBe(['aeb-mocked']);
});

it('leaves the lists the site repository hands out as they were', function (): void {
    $site = siteCollections(['pages' => memoryCollection('pages')]);
    $repository = new ShippedCollections($site, ServiceProvider::shippedCollections(...));
    $repository->all();
    $repository->handles();

    expect($site->all()->count())->toBe(1)
        ->and($repository->all()->count())->toBe(3)
        ->and($site->handles()->all())->toBe(['pages']);
});

it('hands out the collections and their handles indexed from 0, as Statamic reads them', function (): void {
    $handles = Collection::handles()->all();

    expect(array_is_list($handles))->toBeTrue()
        ->and($handles[0] ?? null)->toBeString()
        ->and(array_is_list(Collection::all()->all()))->toBeTrue();
});

it('gives a site with no list collection one, with the list blueprint', function (): void {
    $lists = Collection::findByHandle('campaign_lists');
    if (! $lists instanceof CollectionObject) {
        throw new RuntimeException('There is no list collection.');
    }

    $blueprint = $lists->entryBlueprint();
    if (! $blueprint instanceof StatamicBlueprint) {
        throw new RuntimeException('The list collection has no blueprint.');
    }

    expect(Collection::handleExists('campaign_lists'))->toBeTrue()
        ->and($lists->title())->toBe('Campaign Lists')
        ->and($blueprint->fields()->all()->keys()->all())->toContain('title', 'sendy_list_id', 'last_complaint_rate', 'complaint_rate_reviewed');
});

it('ships the list collection under the configured handle', function (): void {
    config(['aether-email-builder.list_collection' => 'mailing_lists']);

    expect(Collection::handleExists('mailing_lists'))->toBeTrue()
        ->and(Collection::findByHandle('mailing_lists')?->handle())->toBe('mailing_lists')
        ->and(Collection::findByHandle('campaign_lists'))->toBeNull();
});

it('keeps the site own collection of the list handle in place of the shipped one', function (): void {
    $own = memoryCollection('campaign_lists', 'Our lists');
    $repository = shippedOver(['campaign_lists' => $own]);
    $campaigns = $repository->findByHandle('campaigns');

    expect($repository->findByHandle('campaign_lists'))->toBe($own)
        ->and($repository->all()->all())->toBe([$own, $campaigns])
        ->and($repository->handles()->all())->toBe(['campaign_lists', 'campaigns']);
});

it('puts the shipped list collection in every site', function (): void {
    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'en' => ['name' => 'English', 'url' => '/', 'locale' => 'en_US'],
        'fr' => ['name' => 'French', 'url' => '/fr/', 'locale' => 'fr_FR'],
    ]);
    $lists = Collection::findByHandle('campaign_lists');
    $sites = $lists instanceof CollectionObject ? $lists->sites() : null;

    expect($sites instanceof IlluminateCollection ? $sites->all() : null)->toBe(['en', 'fr']);
});

it('indexes the lists from 0 even when the site repository keys them by handle', function (): void {
    $pages = memoryCollection('pages');
    $repository = new ShippedCollections(siteCollections(['pages' => $pages], keyed: true), ServiceProvider::shippedCollections(...));

    expect($repository->handles()->all())->toBe(['pages', 'campaigns', 'campaign_lists'])
        ->and($repository->all()->all())->toBe([$pages, $repository->findByHandle('campaigns'), $repository->findByHandle('campaign_lists')]);
});
