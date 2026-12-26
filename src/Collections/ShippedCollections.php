<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Collections;

use Closure;
use Illuminate\Support\Collection as IlluminateCollection;
use Statamic\Contracts\Entries\Collection;
use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Exceptions\CollectionNotFoundException;

/**
 * The site's collection repository, with the add-on's collections added where the site has none.
 *
 * The add-on ships the campaign and list collections as definitions rather than as files in the
 * site, so a site that requires the add-on can author campaigns without creating either. A site
 * that has its own collection of a shipped handle keeps it: every read asks the site's repository
 * first. Anything else, such as saving, deleting and the preview targets, goes to the site's
 * repository unchanged, so saving a shipped collection writes it into the site, which then owns it.
 *
 * It is not final, because a facade mock is made from the class the facade resolves to, and a
 * site's tests that mock the `Collection` facade would fail on a final class.
 */
class ShippedCollections implements CollectionRepository
{
    /**
     * The shipped collections by handle, each made on first use.
     *
     * @var array<string, Collection>
     */
    private array $shipped = [];

    /**
     * Wrap the site's repository.
     *
     * @param  CollectionRepository  $inner  The site's collection repository.
     * @param  Closure(): array<string, Closure(Collection): Collection>  $definitions  Each shipped collection's set-up, by its handle, read when it is needed.
     */
    public function __construct(
        private readonly CollectionRepository $inner,
        private readonly Closure $definitions,
    ) {}

    /**
     * The site's collections, and each shipped one whose handle the site has none of.
     *
     * @return IlluminateCollection<array-key, mixed>
     */
    #[\Override]
    public function all(): IlluminateCollection
    {
        $all = $this->inner->all();
        $missing = $this->missingHandles();

        // Add to a copy, so a list the site's repository keeps is not changed; Statamic's lists are
        // indexed from 0, and a reader takes the first with [0]
        return $missing === [] ? $all : $all->concat(array_map($this->shipped(...), $missing))->values();
    }

    /**
     * The collection of a handle.
     *
     * @param  mixed  $id  The handle.
     */
    #[\Override]
    public function find($id): ?Collection
    {
        return $this->findByHandle($id);
    }

    /**
     * The site's collection of a handle, or else the shipped one of that handle.
     *
     * @param  mixed  $handle  The handle.
     */
    #[\Override]
    public function findByHandle($handle): ?Collection
    {
        $found = $this->inner->findByHandle($handle);
        if ($found instanceof Collection || ! is_string($handle) || ! array_key_exists($handle, ($this->definitions)())) {
            return $found;
        }

        return $this->shipped($handle);
    }

    /**
     * The collection mounted on an entry; the shipped collections have no mount.
     *
     * @param  mixed  $mount  The entry.
     */
    #[\Override]
    public function findByMount($mount): ?Collection
    {
        return $this->inner->findByMount($mount);
    }

    /**
     * The collection of a handle.
     *
     * @param  mixed  $id  The handle.
     *
     * @throws CollectionNotFoundException When there is none.
     */
    #[\Override]
    public function findOrFail($id): Collection
    {
        return $this->find($id) ?? throw new CollectionNotFoundException($id);
    }

    /**
     * A new collection, from the site's repository.
     *
     * @param  string|null  $handle  The handle.
     */
    #[\Override]
    public function make(?string $handle = null): Collection
    {
        return $this->inner->make($handle);
    }

    /**
     * The handles of every collection, the shipped ones included.
     *
     * @return IlluminateCollection<array-key, mixed>
     */
    #[\Override]
    public function handles(): IlluminateCollection
    {
        $handles = $this->inner->handles();
        $missing = $this->missingHandles();

        // Add to a copy indexed from 0, as Statamic's own list is; its entries fieldtype reads [0]
        return $missing === [] ? $handles : $handles->concat($missing)->values();
    }

    /**
     * Whether a collection of a handle exists, the shipped ones included.
     *
     * @param  string  $handle  The handle.
     */
    #[\Override]
    public function handleExists(string $handle): bool
    {
        return $this->handles()->contains($handle);
    }

    /**
     * The structured collections; the shipped collections have no structure.
     *
     * @return IlluminateCollection<array-key, mixed>
     */
    #[\Override]
    public function whereStructured(): IlluminateCollection
    {
        return $this->inner->whereStructured();
    }

    /**
     * Pass anything else to the site's repository.
     *
     * @param  string  $method  The method.
     * @param  array<int, mixed>  $arguments  Its arguments.
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->{$method}(...$arguments);
    }

    /**
     * The shipped handles the site has no collection of, in the order they are defined.
     *
     * @return array<int, string>
     */
    private function missingHandles(): array
    {
        $site = $this->inner->handles();

        return array_filter(array_keys(($this->definitions)()), static fn (string $handle): bool => ! $site->contains($handle));
    }

    /**
     * The shipped collection of a handle, made once.
     *
     * @param  string  $handle  A shipped handle.
     */
    private function shipped(string $handle): Collection
    {
        return $this->shipped[$handle] ??= (($this->definitions)()[$handle])($this->inner->make($handle));
    }
}
