<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Collections;

use Closure;
use Illuminate\Support\Collection as IlluminateCollection;
use Statamic\Contracts\Entries\Collection;
use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Exceptions\CollectionNotFoundException;

/**
 * The site's collection repository, with the add-on's campaign collection added where the site has none.
 *
 * The add-on ships the campaign collection as a definition rather than as a file in the site, so a
 * site that requires the add-on can author campaigns without creating one. A site that has its own
 * collection of that handle keeps it: every read asks the site's repository first. Anything else,
 * such as saving, deleting and the preview targets, goes to the site's repository unchanged, so
 * saving the shipped collection writes it into the site, which then owns it.
 *
 * It is not final, because a facade mock is made from the class the facade resolves to, and a
 * site's tests that mock the `Collection` facade would fail on a final class.
 */
class ShippedCollections implements CollectionRepository
{
    /**
     * The shipped collection by handle, each made on first use.
     *
     * @var array<string, Collection>
     */
    private array $shipped = [];

    /**
     * Wrap the site's repository.
     *
     * @param  CollectionRepository  $inner  The site's collection repository.
     * @param  Closure(): string  $handle  The campaign collection's handle, read when it is needed.
     * @param  Closure(Collection): Collection  $define  Sets up the shipped collection, made with that handle.
     */
    public function __construct(
        private readonly CollectionRepository $inner,
        private readonly Closure $handle,
        private readonly Closure $define,
    ) {}

    /**
     * The site's collections, and the shipped one when the site has none of its handle.
     *
     * @return IlluminateCollection<array-key, mixed>
     */
    #[\Override]
    public function all(): IlluminateCollection
    {
        $all = $this->inner->all();
        $shipped = $this->shippedUnlessSiteHasOne();

        // Add to a copy, so a list the site's repository keeps is not changed; Statamic's lists are
        // indexed from 0, and a reader takes the first with [0]
        return $shipped instanceof Collection ? $all->concat([$shipped])->values() : $all;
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
     * The site's collection of a handle, or else the shipped one when the handle is its.
     *
     * @param  mixed  $handle  The handle.
     */
    #[\Override]
    public function findByHandle($handle): ?Collection
    {
        $found = $this->inner->findByHandle($handle);
        if ($found instanceof Collection || $handle !== ($this->handle)()) {
            return $found;
        }

        return $this->shipped();
    }

    /**
     * The collection mounted on an entry; the shipped collection has no mount.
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
     * The handles of every collection, the shipped one included.
     *
     * @return IlluminateCollection<array-key, mixed>
     */
    #[\Override]
    public function handles(): IlluminateCollection
    {
        $handles = $this->inner->handles();
        $handle = ($this->handle)();

        // Add to a copy indexed from 0, as Statamic's own list is; its entries fieldtype reads [0]
        return $handles->contains($handle) ? $handles : $handles->concat([$handle])->values();
    }

    /**
     * Whether a collection of a handle exists, the shipped one included.
     *
     * @param  string  $handle  The handle.
     */
    #[\Override]
    public function handleExists(string $handle): bool
    {
        return $this->handles()->contains($handle);
    }

    /**
     * The structured collections; the shipped collection has no structure.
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
     * The shipped collection, or null when the site has its own of that handle.
     */
    private function shippedUnlessSiteHasOne(): ?Collection
    {
        return $this->inner->handles()->contains(($this->handle)()) ? null : $this->shipped();
    }

    /**
     * The shipped collection, made once.
     */
    private function shipped(): Collection
    {
        $handle = ($this->handle)();

        return $this->shipped[$handle] ??= ($this->define)($this->inner->make($handle));
    }
}
