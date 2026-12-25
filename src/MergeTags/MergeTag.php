<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\MergeTags;

use InvalidArgumentException;

/**
 * A merge tag a campaign may use, such as `{{ first_name }}`.
 *
 * A tag's value is the recipient's own, filled in once per recipient at send time; a
 * recipient with no value gets the fallback, so no email goes out with the tag empty.
 */
final readonly class MergeTag
{
    /**
     * The tag.
     *
     * @param  string  $handle  The name written between the braces: lowercase letters, digits and underscores, starting with a letter.
     * @param  string  $description  What the tag is, for the people writing campaigns.
     * @param  string  $sample  The value a preview or test send shows.
     * @param  string  $fallback  The value a recipient with no value gets.
     *
     * @throws InvalidArgumentException When the handle is malformed, or the sample or fallback is empty.
     */
    public function __construct(
        public string $handle,
        public string $description,
        public string $sample,
        public string $fallback,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]*\z/', $handle) !== 1) {
            throw new InvalidArgumentException("The merge tag handle '{$handle}' must be lowercase letters, digits and underscores, starting with a letter.");
        }

        if (trim($sample) === '' || trim($fallback) === '') {
            throw new InvalidArgumentException("The merge tag '{$handle}' needs a sample and a fallback, so it never renders as empty text.");
        }
    }
}
