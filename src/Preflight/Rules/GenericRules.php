<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight\Rules;

use InvalidArgumentException;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\RulePack;

/**
 * The add-on's own preflight rules, which apply to any sender: the ones the law and accessibility require, and hygiene warnings.
 *
 * Rules that encode one organization's policy (its brand, sender domains,
 * health-privacy and list-provenance rules) belong in the host's own pack.
 */
final readonly class GenericRules implements RulePack
{
    /**
     * The settings and their defaults.
     *
     * @var array<string, int>
     */
    public const array DEFAULTS = [
        'subject_max_length' => 60,
        'preheader_max_length' => 100,
        'words_per_image' => 50,
        'image_max_bytes' => 1_000_000,
        'animated_image_max_bytes' => 1_000_000,
    ];

    /**
     * Hold the settings the rules need.
     *
     * @param  int  $subjectMaxLength  The longest subject that does not warn.
     * @param  int  $preheaderMaxLength  The longest preheader that does not warn.
     * @param  int  $wordsPerImage  The fewest words of text per image that do not warn.
     * @param  int  $imageMaxBytes  The heaviest still image, in bytes, that does not warn.
     * @param  int  $animatedImageMaxBytes  The heaviest animated GIF, in bytes, that does not warn.
     */
    public function __construct(
        private int $subjectMaxLength = self::DEFAULTS['subject_max_length'],
        private int $preheaderMaxLength = self::DEFAULTS['preheader_max_length'],
        private int $wordsPerImage = self::DEFAULTS['words_per_image'],
        private int $imageMaxBytes = self::DEFAULTS['image_max_bytes'],
        private int $animatedImageMaxBytes = self::DEFAULTS['animated_image_max_bytes'],
    ) {}

    /**
     * Build the pack from the `aether-email-builder.preflight` config.
     *
     * @param  mixed  $config  The config: an array of the settings in {@see DEFAULTS}, any of them left out, or null.
     *
     * @throws InvalidArgumentException When the config is not an array, holds an unknown key, or a setting is not a positive whole number.
     */
    public static function fromConfig(mixed $config): self
    {
        $config ??= [];
        if (! is_array($config)) {
            throw new InvalidArgumentException('The `aether-email-builder.preflight` config is not an array.');
        }

        $settings = self::DEFAULTS;
        foreach ($config as $key => $value) {
            if (! is_string($key) || ! array_key_exists($key, self::DEFAULTS)) {
                throw new InvalidArgumentException("The `aether-email-builder.preflight` config has the unknown key '{$key}'.");
            }

            if (! is_int($value) || $value < 1) {
                throw new InvalidArgumentException("The `aether-email-builder.preflight.{$key}` config is not a positive whole number.");
            }

            $settings[$key] = $value;
        }

        return new self($settings['subject_max_length'], $settings['preheader_max_length'], $settings['words_per_image'], $settings['image_max_bytes'], $settings['animated_image_max_bytes']);
    }

    /**
     * {@inheritDoc}
     *
     * @return list<PreflightRule>
     */
    public function rules(): array
    {
        return [
            new PostalAddress,
            new Unsubscribe,
            new Links,
            new LinkText,
            new AltText,
            new HeadingOrder,
            new SubjectLine($this->subjectMaxLength),
            new Preheader($this->preheaderMaxLength),
            new ImageTextRatio($this->wordsPerImage),
            new ImageWeight($this->imageMaxBytes, $this->animatedImageMaxBytes),
        ];
    }
}
