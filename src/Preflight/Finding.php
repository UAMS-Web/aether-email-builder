<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight;

use InvalidArgumentException;

/**
 * One thing a preflight rule found: the rule, how much it holds the campaign back, what to fix, and why.
 */
final readonly class Finding
{
    /**
     * Hold one finding.
     *
     * @param  string  $rule  The rule's identifier, such as `generic.postal_address`.
     * @param  Severity  $severity  Whether it blocks sending or only warns.
     * @param  string  $message  What is wrong and what to do about it, for the editor.
     * @param  string  $authority  The law, standard or policy the rule enforces.
     *
     * @throws InvalidArgumentException When the rule, message or authority is blank.
     */
    public function __construct(
        public string $rule,
        public Severity $severity,
        public string $message,
        public string $authority,
    ) {
        foreach (['rule' => $rule, 'message' => $message, 'authority' => $authority] as $name => $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException("A preflight finding needs a {$name}.");
            }
        }
    }

    /**
     * A finding that blocks sending.
     *
     * @param  string  $rule  The rule's identifier.
     * @param  string  $message  What is wrong and what to do about it.
     * @param  string  $authority  The law, standard or policy the rule enforces.
     */
    public static function blocker(string $rule, string $message, string $authority): self
    {
        return new self($rule, Severity::Blocker, $message, $authority);
    }

    /**
     * A finding that only warns.
     *
     * @param  string  $rule  The rule's identifier.
     * @param  string  $message  What is wrong and what to do about it.
     * @param  string  $authority  The law, standard or policy the rule enforces.
     */
    public static function warning(string $rule, string $message, string $authority): self
    {
        return new self($rule, Severity::Warning, $message, $authority);
    }

    /**
     * The finding as plain data, for the Control Panel.
     *
     * @return array{rule: string, severity: string, message: string, authority: string}
     */
    public function toArray(): array
    {
        return ['rule' => $this->rule, 'severity' => $this->severity->value, 'message' => $this->message, 'authority' => $this->authority];
    }
}
