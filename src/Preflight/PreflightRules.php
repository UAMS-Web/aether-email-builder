<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight;

/**
 * The preflight rules every campaign is checked against: the add-on's generic rules and any the host adds.
 *
 * A host adds its pack from its service provider's `boot()` method:
 *
 *     $this->app->make(PreflightRules::class)->add(new BrandRules);
 */
final class PreflightRules
{
    /**
     * The rules, in the order they were added.
     *
     * @var list<PreflightRule>
     */
    private array $rules = [];

    /**
     * Add rules, or packs of rules.
     *
     * @param  PreflightRule|RulePack  ...$rules  The rules or packs to add.
     */
    public function add(PreflightRule|RulePack ...$rules): self
    {
        foreach ($rules as $rule) {
            array_push($this->rules, ...($rule instanceof RulePack ? $rule->rules() : [$rule]));
        }

        return $this;
    }

    /**
     * Every rule added.
     *
     * @return list<PreflightRule>
     */
    public function all(): array
    {
        return $this->rules;
    }
}
