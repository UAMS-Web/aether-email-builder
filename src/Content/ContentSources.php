<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Content;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Statamic\Sites\Site;
use Throwable;
use UAMSWeb\Aether\EmailBuilder\Compiler\BlockNumber;

/**
 * The sources of the content sets, by set handle.
 *
 * News and people read entries as the `content` config says; events has none until a host
 * registers one. A host replaces any of them from its provider's `boot()`.
 */
final class ContentSources
{
    /**
     * The content sets.
     *
     * @var list<string>
     */
    public const array SETS = ['email_news', 'email_people', 'email_events'];

    /**
     * The registered sources, by set handle.
     *
     * @var array<string, ContentSource>
     */
    private array $sources = [];

    /**
     * The sources the config describes.
     *
     * @param  mixed  $config  The `aether-email-builder.content` config.
     */
    public static function fromConfig(mixed $config): self
    {
        $sources = new self;
        foreach (['news' => 'email_news', 'people' => 'email_people'] as $key => $set) {
            $settings = is_array($config) ? ($config[$key] ?? null) : null;
            $source = EntriesSource::fromConfig($settings);
            if ($source instanceof EntriesSource) {
                $sources->register($set, $source);
            }
        }

        return $sources;
    }

    /**
     * Give a content set its source, replacing any it has.
     *
     * @param  string  $set  The set's handle, one of {@see SETS}.
     * @param  ContentSource  $source  The source.
     *
     * @throws InvalidArgumentException When the handle is not a content set.
     */
    public function register(string $set, ContentSource $source): void
    {
        if (! in_array($set, self::SETS, true)) {
            throw new InvalidArgumentException("'{$set}' is not a content set.");
        }

        $this->sources[$set] = $source;
    }

    /**
     * A set's source, or null when it has none it can use.
     *
     * @param  string  $set  The set's handle.
     */
    public function find(string $set): ?ContentSource
    {
        $source = $this->sources[$set] ?? null;

        return $source?->available() === true ? $source : null;
    }

    /**
     * Put into each content block of a campaign what it lists now, so the compile holds it.
     *
     * @param  list<array<string, mixed>>  $blocks  The blocks.
     * @param  Site  $site  The sending site.
     * @return list<array<string, mixed>> The blocks, each content block with its `items` and `missing`.
     *
     * @throws InvalidArgumentException When a content block's set has no source.
     */
    public function fill(array $blocks, Site $site): array
    {
        foreach ($blocks as $index => $block) {
            $type = $block['type'] ?? null;
            if (! is_string($type) || ! in_array($type, self::SETS, true)) {
                continue;
            }

            $source = $this->find($type) ?? throw new InvalidArgumentException(BlockNumber::label($index)." is the set '{$type}', which has no content source.");
            // A host's source reads what it likes; a failure is a finding, not an error page
            try {
                $selection = $source->select($block, $site);
            } catch (Throwable $exception) {
                Log::error("The content source of '{$type}' failed: {$exception->getMessage()}", ['set' => $type, 'site' => $site->handle(), 'exception' => $exception]);

                throw new InvalidArgumentException(BlockNumber::label($index)." could not be read from the source of '{$type}'. Try again, or remove the block.", previous: $exception);
            }

            $block['items'] = array_map(fn (ContentItem $item): array => [
                'title' => $item->title,
                'url' => $item->url,
                'summary' => $item->summary,
                'meta' => $item->meta,
                'id' => $item->id,
            ], $selection->items);
            $block['missing'] = $selection->missing;
            $blocks[$index] = $block;
        }

        return $blocks;
    }

    /**
     * Why blocks filled earlier may no longer be sent: each item that is no longer public, and each source that cannot say.
     *
     * Only the listed items are asked about, so something newer that a set would list now is no
     * reason. An item is passed over when its source is not a {@see ChecksListedContent} or gave
     * it no identifier, which is so for every item filled before v0.6.0.
     *
     * @param  list<array<string, mixed>>  $blocks  The blocks, as {@see fill()} returned them.
     * @param  Site  $site  The sending site.
     * @return list<string> The reasons, for the editor; empty when every item may still be listed.
     */
    public function withdrawn(array $blocks, Site $site): array
    {
        $reasons = [];
        foreach ($blocks as $index => $block) {
            $type = $block['type'] ?? null;
            $items = is_string($type) && in_array($type, self::SETS, true) ? self::items($block) : [];
            if (! is_string($type) || $items === []) {
                continue;
            }

            // What cannot be checked is not sent, as with a rule that cannot run
            try {
                $source = $this->find($type) ?? throw new RuntimeException('It has no usable source.');
                foreach ($items as $item) {
                    if ($source instanceof ChecksListedContent && $item['id'] !== '' && ! $source->mayStillList($item['id'], $site)) {
                        $reasons[] = BlockNumber::label($index)." lists '{$item['title']}', which is no longer public.";
                    }
                }
            } catch (Throwable $exception) {
                Log::error("The content source of '{$type}' failed: {$exception->getMessage()}", ['set' => $type, 'site' => $site->handle(), 'exception' => $exception]);
                $reasons[] = 'What block '.BlockNumber::of($index)." lists could not be checked with the source of '{$type}'.";
            }
        }

        return $reasons;
    }

    /**
     * A content block's items, as {@see fill()} wrote them.
     *
     * @param  array<string, mixed>  $block  The block.
     * @return list<array{title: string, url: string, summary: string, meta: string, id: string}>
     */
    public static function items(array $block): array
    {
        $items = [];
        foreach (is_array($block['items'] ?? null) ? $block['items'] : [] as $item) {
            if (is_array($item)) {
                $items[] = [
                    'title' => is_string($item['title'] ?? null) ? $item['title'] : '',
                    'url' => is_string($item['url'] ?? null) ? $item['url'] : '',
                    'summary' => is_string($item['summary'] ?? null) ? $item['summary'] : '',
                    'meta' => is_string($item['meta'] ?? null) ? $item['meta'] : '',
                    'id' => is_string($item['id'] ?? null) ? $item['id'] : '',
                ];
            }
        }

        return $items;
    }
}
