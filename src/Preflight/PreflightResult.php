<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight;

/**
 * What a preflight check found: blockers that stop a campaign being sent, and warnings.
 */
final readonly class PreflightResult
{
    /**
     * Hold what a check found.
     *
     * @param  list<Finding>  $findings  Every finding, in the order the rules ran.
     */
    public function __construct(public array $findings) {}

    /**
     * The findings that stop the campaign being sent.
     *
     * @return list<Finding>
     */
    public function blockers(): array
    {
        return $this->withSeverity(Severity::Blocker);
    }

    /**
     * The findings that only warn.
     *
     * @return list<Finding>
     */
    public function warnings(): array
    {
        return $this->withSeverity(Severity::Warning);
    }

    /**
     * Whether the campaign may be sent: true when nothing blocks it.
     */
    public function passes(): bool
    {
        return $this->blockers() === [];
    }

    /**
     * The result as plain data, for the Control Panel.
     *
     * @return array{passes: bool, blockers: list<array{rule: string, severity: string, message: string, authority: string}>, warnings: list<array{rule: string, severity: string, message: string, authority: string}>}
     */
    public function toArray(): array
    {
        return [
            'passes' => $this->passes(),
            'blockers' => array_map(fn (Finding $finding): array => $finding->toArray(), $this->blockers()),
            'warnings' => array_map(fn (Finding $finding): array => $finding->toArray(), $this->warnings()),
        ];
    }

    /**
     * The findings of one severity.
     *
     * @param  Severity  $severity  The severity.
     * @return list<Finding>
     */
    private function withSeverity(Severity $severity): array
    {
        return array_values(array_filter($this->findings, fn (Finding $finding): bool => $finding->severity === $severity));
    }
}
