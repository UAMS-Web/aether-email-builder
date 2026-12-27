<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Content;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Statamic\Entries\Collection as CollectionObject;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as Entries;
use Statamic\Query\Builder as StacheBuilder;
use Statamic\Query\EloquentQueryBuilder as EloquentBuilder;
use Statamic\Sites\Site;
use Statamic\Statamic;

/**
 * Lists entries of one collection: the ones picked, or else the newest of the sending site.
 *
 * With nothing picked, a dated collection gives its newest entries, narrowed to the chosen
 * categories; a collection without dates has no newest, so it lists only chosen categories.
 * Only published entries of the sending site with a web address of their own are listed. The
 * newest also leave out what the collection keeps out of listings: a future or past date it
 * does not show publicly, and an entry that redirects elsewhere.
 */
final readonly class EntriesSource implements ChecksListedContent
{
    /**
     * The most items one set lists.
     */
    public const int MAX = 10;

    /**
     * How long a summary may be before it is cut.
     */
    private const int SUMMARY = 200;

    /**
     * Read from a collection.
     *
     * @param  string  $collection  The collection's handle.
     * @param  string|null  $categoryField  The entry field that holds its categories, or null for none.
     * @param  string|null  $categoryCollection  The collection the categories are entries of, or null for none.
     * @param  string|null  $summaryField  The entry field a summary is read from, or null for none.
     */
    public function __construct(
        private string $collection,
        private ?string $categoryField = null,
        private ?string $categoryCollection = null,
        private ?string $summaryField = null,
    ) {}

    /**
     * The source a config entry describes, or null when it names no collection.
     *
     * @param  mixed  $settings  An entry of the `aether-email-builder.content` config.
     */
    public static function fromConfig(mixed $settings): ?self
    {
        if (! is_array($settings)) {
            return null;
        }

        $text = fn (string $key): ?string => is_string($value = $settings[$key] ?? null) && $value !== '' ? $value : null;
        $collection = $text('collection');

        return $collection === null ? null : new self($collection, $text('category_field'), $text('category_collection'), $text('summary_field'));
    }

    public function available(): bool
    {
        return Collection::handleExists($this->collection);
    }

    public function fields(): array
    {
        $categorized = $this->categoryField !== null && $this->categoryCollection !== null && Collection::handleExists($this->categoryCollection);
        $collection = Collection::findByHandle($this->collection);
        $empty = match (true) {
            $collection instanceof CollectionObject && $collection->dated() === true => 'Leave empty to list the newest.',
            $categorized => 'Or leave empty and choose categories.',
            default => 'Nothing is listed until something is picked.',
        };

        $fields = [['handle' => 'picks', 'field' => [
            'type' => 'entries',
            'display' => 'Picks',
            'instructions' => 'Pick what to list, in order. '.$empty,
            'collections' => [$this->collection],
            'max_items' => self::MAX,
            'create' => false,
        ]]];

        if ($categorized) {
            $fields[] = ['handle' => 'categories', 'field' => [
                'type' => 'entries',
                'display' => 'Categories',
                'instructions' => 'With nothing picked, list only what is in these.',
                'collections' => [$this->categoryCollection],
                'create' => false,
            ]];
        }

        return $fields;
    }

    public function select(array $values, Site $site): ContentSelection
    {
        $handle = is_string($value = $site->handle()) ? $value : '';
        $picks = self::ids($values['picks'] ?? null);

        if ($picks !== []) {
            $items = [];
            foreach ($picks as $id) {
                $item = $this->picked($id, $handle);
                if ($item instanceof ContentItem) {
                    $items[] = $item;
                }
            }

            return new ContentSelection($items, count($picks) - count($items));
        }

        return new ContentSelection($this->newest($values, $handle));
    }

    public function mayStillList(string $id, Site $site): bool
    {
        return $this->picked($id, is_string($handle = $site->handle()) ? $handle : '') instanceof ContentItem;
    }

    /**
     * One entry of a site as an item, or null when it is not published there or has no address of its own.
     *
     * @param  string  $id  The entry's identifier, on any site.
     * @param  string  $site  The site's handle.
     */
    private function picked(string $id, string $site): ?ContentItem
    {
        $entry = Entries::find($id);
        $localized = $entry instanceof Entry && $entry->collectionHandle() === $this->collection ? $entry->in($site) : null;

        return $localized instanceof Entry && $localized->status() === 'published' ? $this->item($localized) : null;
    }

    /**
     * The newest published entries of a site, narrowed to the chosen categories.
     *
     * @param  array<string, mixed>  $values  The set's values.
     * @param  string  $site  The site's handle.
     * @return list<ContentItem>
     */
    private function newest(array $values, string $site): array
    {
        $collection = Collection::findByHandle($this->collection);
        $categories = $this->categoryField === null ? [] : self::ids($values['categories'] ?? null);
        $dated = $collection instanceof CollectionObject && $collection->dated() === true;
        if (! $dated && $categories === []) {
            return [];
        }

        // Statamic's query contracts declare no methods, so take whichever driver's builder this is
        $query = Entries::query();
        if (! $query instanceof StacheBuilder && ! $query instanceof EloquentBuilder) {
            throw new RuntimeException('The entry query cannot be read.');
        }

        $query->where('collection', $this->collection);
        $query->where('site', $site);
        $query->whereNull('redirect');

        // An unlisted date counts as published, so the collection's listing rule is applied too
        if ($dated && $collection->futureDateBehavior() !== 'public') {
            $query->where('date', '<=', now());
        }

        if ($dated && $collection->pastDateBehavior() !== 'public') {
            $query->where('date', '>=', now());
        }
        if (method_exists($query, 'whereStatus')) {
            $query->whereStatus('published');
        }

        if ($categories !== []) {
            $field = (string) $this->categoryField;
            $query->where(function (StacheBuilder|EloquentBuilder $nested) use ($field, $categories): void {
                foreach ($categories as $category) {
                    $nested->orWhereJsonContains($field, $category);
                }

                // A field that takes one category saves it as text, which the above never matches
                $nested->orWhereIn($field, $categories);
            });
        }

        $limit = is_numeric($values['limit'] ?? null) ? max(1, min(self::MAX, (int) $values['limit'])) : 3;
        $items = [];
        $query->orderBy($dated ? 'date' : 'title', $dated ? 'desc' : 'asc');
        // The database driver's builder passes `limit` on, so ask whether it can be called
        if (is_callable([$query, 'limit'])) {
            $query->limit($limit);
        }

        $entries = $query->get();
        foreach (is_iterable($entries) ? $entries : [] as $entry) {
            $item = $entry instanceof Entry && $entry->status() === 'published' ? $this->item($entry) : null;
            if ($item instanceof ContentItem) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * An entry as an item, or null when it has no address of its own.
     *
     * @param  Entry  $entry  The entry.
     */
    private function item(Entry $entry): ?ContentItem
    {
        $url = $entry->url() === null ? null : $entry->absoluteUrl();
        $title = $entry->value('title');
        // A redirect can point at an address an email cannot link to
        if (! is_string($url) || preg_match('#\Ahttps?://#i', $url) !== 1 || ! is_string($title) || trim($title) === '') {
            return null;
        }

        $summary = $this->summaryField === null ? null : $entry->value($this->summaryField);
        $summary = is_string($summary) ? Str::limit(self::plain($summary), self::SUMMARY) : '';

        $collection = $entry->collection();
        $date = $collection instanceof CollectionObject && $collection->dated() === true ? $entry->date() : null;

        // A time of day is shown in the site's display timezone; a date alone is left as saved
        if ($date instanceof Carbon && $entry->hasTime()) {
            $date = $date->copy()->setTimezone(Statamic::displayTimezone());
        }

        return new ContentItem(trim($title), $url, $summary, $date instanceof DateTimeInterface ? $date->format('F j, Y') : '', is_string($id = $entry->id()) || is_int($id) ? (string) $id : '');
    }

    /**
     * A summary as plain text: tags removed and entities read. A `<` that opens no tag, as in
     * "below <140", is text and stays.
     *
     * @param  string  $value  The saved text or HTML.
     */
    private static function plain(string $value): string
    {
        $value = (string) preg_replace('#</(?:p|div|li|h[1-6])>|<br\s*/?>#i', ' ', $value);
        $value = (string) preg_replace('#<!--.*?-->|</?[a-z][^<>]*>#is', '', $value);

        return Str::squish(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * The entry identifiers a field holds, one or many.
     *
     * @param  mixed  $value  The saved value.
     * @return list<string>
     */
    private static function ids(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [$value], fn (mixed $id): bool => is_string($id) && $id !== ''));
    }
}
