<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Archive;

use Dom\Element;
use Dom\HTMLDocument;
use RuntimeException;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTag;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;

/**
 * Turns a frozen email into the part of a web page that shows it.
 *
 * The email is not compiled again: its own body is taken as frozen, less what belongs
 * to one recipient or to a mail client. The hidden preheader, the view-in-browser line
 * and the unsubscribe line are left out, and each merge placeholder takes the value
 * that is the same for everyone, or the tag's fallback.
 */
final readonly class ArchivedEmail
{
    /**
     * Hold what a fragment is made with.
     *
     * @param  MergeTagRegistry  $mergeTags  The merge tags, for their fallbacks.
     * @param  string  $unsubscribe  The unsubscribe link placeholder the email carries.
     */
    public function __construct(
        private MergeTagRegistry $mergeTags,
        private string $unsubscribe,
    ) {}

    /**
     * The HTML a page shows for a send.
     *
     * @param  ArchivedSend  $send  The send.
     * @param  string  $url  The page's own address, for a link to the web version.
     *
     * @throws RuntimeException When the frozen email has no body.
     */
    public function fragment(ArchivedSend $send, string $url): string
    {
        $document = HTMLDocument::createFromString($send->html, LIBXML_NOERROR, 'UTF-8');

        // Leave out what only a mail client shows
        foreach ($document->querySelectorAll('.aeb-preheader, .aeb-webversion') as $element) {
            $element->remove();
        }

        // Take out the recipient's unsubscribe link, and point a link to the web version here
        foreach ($document->querySelectorAll('a[href]') as $link) {
            $address = rawurldecode((string) $link->getAttribute('href'));
            if ($address === '[webversion]') {
                $link->setAttribute('href', $url);
            } elseif ($address === $this->unsubscribe) {
                self::unlink($link);
            }
        }

        $body = $document->body ?? throw new RuntimeException('The frozen email has no body.');

        return $this->filled($body->innerHTML, $send->sharedValues, escape: true);
    }

    /**
     * Fill the merge placeholders of a text with what everyone was sent.
     *
     * @param  string  $text  The text.
     * @param  array<string, string>  $shared  The values that are the same for every recipient.
     * @param  bool  $escape  Whether to escape each value for HTML.
     */
    public function filled(string $text, array $shared, bool $escape = false): string
    {
        return (string) preg_replace_callback(MergeTagRegistry::PLACEHOLDER, function (array $match) use ($shared, $escape): string {
            $tag = $this->mergeTags->find($match[1]);
            $value = $shared[$match[1]] ?? ($tag instanceof MergeTag ? $tag->fallback : '');

            return $escape ? e($value) : $value;
        }, $text);
    }

    /**
     * Remove a footer's unsubscribe line whole, or keep only the text of a link written elsewhere.
     *
     * @param  Element  $link  The link.
     */
    private static function unlink(Element $link): void
    {
        $line = $link->closest('.aeb-footer-text');
        if ($line instanceof Element) {
            $line->remove();

            return;
        }

        $link->replaceWith(...iterator_to_array($link->childNodes));
    }
}
