<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Content;

/**
 * What a source found for a set.
 */
final readonly class ContentSelection
{
    /**
     * Hold the items, and how many picks are left out.
     *
     * @param  list<ContentItem>  $items  The items, in the order they are listed.
     * @param  int  $missing  How many picked things could not be listed.
     */
    public function __construct(
        public array $items = [],
        public int $missing = 0,
    ) {}
}
