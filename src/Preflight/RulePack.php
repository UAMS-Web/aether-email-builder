<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight;

/**
 * A set of preflight rules registered together, such as a host's brand and compliance rules.
 */
interface RulePack
{
    /**
     * The pack's rules.
     *
     * @return list<PreflightRule>
     */
    public function rules(): array;
}
