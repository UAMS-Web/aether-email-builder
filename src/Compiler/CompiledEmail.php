<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

/**
 * The HTML a campaign compiles to, with the measures the preflight gate reads.
 */
final readonly class CompiledEmail
{
    /**
     * The size at which Gmail clips a message's HTML and hides the rest behind a link, in bytes.
     */
    public const int CLIP_BYTES = 102 * 1024;

    /**
     * The share of the clip size at which a message is near enough to warn about.
     */
    public const float NEAR_CLIP_SHARE = 0.9;

    /**
     * The compiled HTML's size in bytes.
     */
    public int $bytes;

    /**
     * Hold the compiled HTML and measure it.
     *
     * @param  string  $html  The compiled HTML document.
     */
    public function __construct(public string $html)
    {
        $this->bytes = strlen($html);
    }

    /**
     * Whether the HTML is near, or past, the size at which some clients clip it.
     */
    public function nearsClipping(): bool
    {
        return $this->bytes >= (int) floor(self::CLIP_BYTES * self::NEAR_CLIP_SHARE);
    }
}
