<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

use InvalidArgumentException;

/**
 * The colors a compiled email uses, as named tokens with a light and a dark value.
 *
 * Every pair of a foreground token and the background it sits on must keep a
 * contrast ratio of at least 4.5:1 (WCAG 2.1 AA for body text) in both modes, so
 * a palette that would lose contrast in either mode cannot be built.
 */
final readonly class EmailPalette
{
    /**
     * The tokens every palette defines, in each mode.
     *
     * @var list<string>
     */
    public const array TOKENS = ['background', 'surface', 'text', 'heading', 'link', 'button', 'button_text', 'divider'];

    /**
     * Each foreground token and the background token it is drawn on.
     *
     * @var array<string, string>
     */
    public const array PAIRS = ['text' => 'surface', 'heading' => 'surface', 'link' => 'surface', 'button_text' => 'button'];

    /**
     * The least contrast ratio a pair may have.
     */
    public const float MIN_CONTRAST = 4.5;

    /**
     * The palette the add-on uses when a site sets none.
     *
     * @var array{light: array<string, string>, dark: array<string, string>}
     */
    public const array DEFAULT = [
        'light' => [
            'background' => '#f4f4f5',
            'surface' => '#ffffff',
            'text' => '#1f2937',
            'heading' => '#111827',
            'link' => '#1d4ed8',
            'button' => '#1d4ed8',
            'button_text' => '#ffffff',
            'divider' => '#d4d4d8',
        ],
        'dark' => [
            'background' => '#09090b',
            'surface' => '#18181b',
            'text' => '#e4e4e7',
            'heading' => '#fafafa',
            'link' => '#93c5fd',
            'button' => '#93c5fd',
            'button_text' => '#111827',
            'divider' => '#3f3f46',
        ],
    ];

    /**
     * Build a palette, refusing a malformed color or a pair below the least contrast.
     *
     * @param  array<string, string>  $light  The light-mode value of every token, as `#rrggbb`.
     * @param  array<string, string>  $dark  The dark-mode value of every token, as `#rrggbb`.
     *
     * @throws InvalidArgumentException When a token is missing or malformed, or a pair loses contrast.
     */
    public function __construct(public array $light, public array $dark)
    {
        foreach (['light' => $light, 'dark' => $dark] as $mode => $colors) {
            // Refuse a missing or malformed token
            foreach (self::TOKENS as $token) {
                $color = $colors[$token] ?? null;
                if (! is_string($color) || preg_match('/\A#[0-9a-fA-F]{6}\z/', $color) !== 1) {
                    throw new InvalidArgumentException("The email palette's {$mode} '{$token}' color must be a #rrggbb value.");
                }
            }

            // Refuse a pair that loses contrast
            foreach (self::PAIRS as $foreground => $background) {
                $ratio = self::contrast($colors[$foreground], $colors[$background]);
                if ($ratio < self::MIN_CONTRAST) {
                    $shown = number_format($ratio, 2);

                    throw new InvalidArgumentException("The email palette's {$mode} '{$foreground}' on '{$background}' has a contrast of {$shown}:1, below 4.5:1.");
                }
            }
        }
    }

    /**
     * The add-on's palette with a site's overrides, as `aether-email-builder.palette` holds them.
     *
     * @param  mixed  $config  The config value: `light` and `dark` lists of token overrides, or null.
     *
     * @throws InvalidArgumentException When the overrides are not shaped as lists of colors, or the result is refused.
     */
    public static function fromConfig(mixed $config): self
    {
        $config ??= [];
        if (! is_array($config)) {
            throw new InvalidArgumentException('The `aether-email-builder.palette` config holds `light` and `dark` lists of colors by token.');
        }

        // Lay each mode's overrides over the defaults
        $modes = [];
        foreach (['light', 'dark'] as $mode) {
            $overrides = $config[$mode] ?? [];
            if (! is_array($overrides)) {
                throw new InvalidArgumentException("The `aether-email-builder.palette.{$mode}` config is a list of colors by token.");
            }

            $colors = self::DEFAULT[$mode];
            foreach ($overrides as $token => $color) {
                if (! in_array($token, self::TOKENS, true)) {
                    throw new InvalidArgumentException("The `aether-email-builder.palette.{$mode}` config names an unknown token '{$token}'.");
                }

                $colors[$token] = is_string($color) ? $color : '';
            }

            $modes[$mode] = $colors;
        }

        return new self($modes['light'], $modes['dark']);
    }

    /**
     * The contrast ratio between two `#rrggbb` colors, from 1 to 21.
     *
     * @param  string  $first  One color.
     * @param  string  $second  The other color.
     */
    public static function contrast(string $first, string $second): float
    {
        $lighter = max(self::luminance($first), self::luminance($second));
        $darker = min(self::luminance($first), self::luminance($second));

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    /**
     * The relative luminance of a `#rrggbb` color, as WCAG 2.1 defines it.
     *
     * @param  string  $color  The color.
     */
    private static function luminance(string $color): float
    {
        $channels = [];
        foreach ([1, 3, 5] as $offset) {
            $value = hexdec(substr($color, $offset, 2)) / 255;
            $channels[] = $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
