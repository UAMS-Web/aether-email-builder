<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Content;

/**
 * One thing a content set lists: a post, a person or an event.
 */
final readonly class ContentItem
{
    /**
     * Hold what the email says about it.
     *
     * @param  string  $title  Its name, as plain text.
     * @param  string  $url  Its canonical address, absolute.
     * @param  string  $summary  A sentence or two about it, as plain text; empty for none.
     * @param  string  $meta  A short line such as a date or a place, as plain text; empty for none.
     * @param  string  $id  What the source knows it by, for {@see ChecksListedContent}; empty for none, and then it is not checked again.
     */
    public function __construct(
        public string $title,
        public string $url,
        public string $summary = '',
        public string $meta = '',
        public string $id = '',
    ) {}
}
