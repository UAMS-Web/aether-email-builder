<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight;

use InvalidArgumentException;

/**
 * The preflight rules every campaign is checked against: the add-on's generic rules and any the host adds.
 *
 * A host adds its pack from its service provider's `boot()` method, and names the fields it added
 * to the campaign and list blueprints for the pack to read, so that an approval covers their values:
 *
 *     $this->app->make(PreflightRules::class)
 *         ->add(new BrandRules)
 *         ->covers(campaign: ['purpose'], lists: ['provenance']);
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
     * The host's campaign fields an approval covers.
     *
     * @var list<string>
     */
    private array $campaignFields = [];

    /**
     * The host's list fields an approval covers.
     *
     * @var list<string>
     */
    private array $listFields = [];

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
     * Name the host's own fields that its rules read, so an approval covers their values and the send record keeps them.
     *
     * The fields of several calls add up, so each pack names its own.
     *
     * @param  list<string>  $campaign  The handles of fields on the campaign.
     * @param  list<string>  $lists  The handles of fields on each list the campaign goes to.
     *
     * @throws InvalidArgumentException When a handle is blank.
     */
    public function covers(array $campaign = [], array $lists = []): self
    {
        foreach ([...$campaign, ...$lists] as $field) {
            if (trim($field) === '') {
                throw new InvalidArgumentException('A field an approval covers needs a handle.');
            }
        }

        $this->campaignFields = array_values(array_unique([...$this->campaignFields, ...$campaign]));
        $this->listFields = array_values(array_unique([...$this->listFields, ...$lists]));

        return $this;
    }

    /**
     * The handles of the host's campaign fields an approval covers.
     *
     * @return list<string>
     */
    public function campaignFields(): array
    {
        return $this->campaignFields;
    }

    /**
     * The handles of the host's list fields an approval covers.
     *
     * @return list<string>
     */
    public function listFields(): array
    {
        return $this->listFields;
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
