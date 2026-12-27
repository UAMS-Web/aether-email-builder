# Preflight

Preflight checks a campaign before it is sent, and its blockers stop the send. This page covers what a check returns, the add-on's own rules, and how a host adds a rule of its own.

`UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight::check($entry)` checks a campaign before it is sent. The result lists **blockers**, which stop a campaign being sent, and **warnings**; each names its rule, says what to fix, and cites the authority the rule enforces. A campaign that cannot be read gets one blocker giving the reason; one that does not compile gets a blocker giving the reason, beside everything else the rules found.

The add-on's generic rules apply to any sender: a postal address, exactly one unsubscribe link, links a reader can follow, descriptive link text, alternative text on every image not marked decorative, heading order, a content set that lists nothing or leaves out a pick, subject, preheader and image-to-text hygiene, the weight of each image picked from the container, an email near the size at which Gmail cuts a message off (since v0.6.0), a sender whose domain publishes SPF, DKIM and DMARC, and no list whose last complaint rate went over the limit unreviewed. The `preflight` config sets the limits they warn at, and the `sending` config the DKIM selectors and the complaint rate limit.

The sender authentication rule looks up the sender's domain in DNS when a campaign is checked. It keeps each answer for ten minutes, or for one minute when there are no records, so a record just published is seen soon after; a failed lookup is not kept. It blocks when a record is missing, when the domain publishes more than one SPF or DMARC record (receivers then apply none), when no DKIM selector is configured for the domain, and when a lookup fails, so a domain it could not check never passes. A host can bind its own `UAMSWeb\Aether\EmailBuilder\Dns\DnsResolver`.

The complaint rate rule reads each list's `last_complaint_rate`, a percentage entered from Sendy's report after a send. Over the limit (0.3% by default), a campaign to the list is blocked until someone ticks the list's **Complaint rate reviewed**. Saving a new rate without ticking it turns the review off again. The rule catalog is in [`docs/specs/campaigns.md`](https://github.com/UAMS-Web/aether-email-builder/blob/main/docs/specs/campaigns.md#preflight).

Rules that encode one organization's policy belong to the host, in a pack it owns. The add-on ships none of them. For the first organization (the UAMS sites, `UAMS-Web/uams-statamic#2341`) they are:

- its brand palette and lockups;
- its approved sender domains;
- the health-privacy notices a campaign must carry;
- the nondiscrimination notices a campaign must carry;
- the provenance of the lists a campaign goes to.

A rule implements `PreflightRule`, returning a `Finding` for each problem; a pack implements `RulePack`. A rule reads the campaign through `PreflightCampaign`: its compiled parts, its entry (with any field the host adds to the campaign blueprints, such as a purpose), and `lists()`, the registry lists it goes to. Each list's `value()` reads a field of its registry entry, including one the host adds to the list blueprint, such as `provenance` or `authorization_basis`. The host adds its rules in its service provider's `boot()` method:

```php
use UAMSWeb\Aether\EmailBuilder\Preflight\Finding;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRule;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;

final class NoPatientTemplateWithoutNotice implements PreflightRule
{
    public function check(PreflightCampaign $campaign): array
    {
        return $campaign->profile() === 'patient' && $campaign->source->brand->notices === []
            ? [Finding::blocker('example.patient_notice', 'Add the nondiscrimination notice to the patient profile.', '45 CFR 92.10')]
            : [];
    }
}

final class NoPatientListWithoutAuthorization implements PreflightRule
{
    public function check(PreflightCampaign $campaign): array
    {
        $findings = [];
        foreach ($campaign->lists() as $list) {
            if ($list->value('provenance') === 'patient_derived' && $list->value('authorization_basis') === null) {
                $findings[] = Finding::blocker('example.authorization_basis', "Record the authorization basis of the list {$list->title}.", '45 CFR 164.508');
            }
        }

        return $findings;
    }
}

// In the host's service provider
public function boot(): void
{
    $this->app->make(PreflightRules::class)->add(new NoPatientTemplateWithoutNotice, new NoPatientListWithoutAuthorization)
        ->covers(lists: ['provenance', 'authorization_basis']);
}
```

## Fields an approval covers

Since v0.5.0, `PreflightRules::covers()` names the campaign and list fields the host's rules read, by handle:

```php
$rules->covers(campaign: ['purpose'], lists: ['provenance', 'authorization_basis']);
```

An approval then covers their values: changing one on the campaign, or on a list the campaign goes to, voids the approval, and changing any other field does not. The send record keeps each value as it was at the send, under `fields`. Several packs can each name their own; the calls add up. A host that names none has the same approvals as before, and naming a field, or no longer naming it, voids the approvals already given.

Name every field a rule reads. A rule runs when a campaign is approved, when it is sent and again when a scheduled send is due, so a value it blocks is caught then either way; naming the field is what makes a change from one allowed value to another need a new approval.

A covered field that changes on a list while a scheduled send waits stops that send too, since the approval was given for the value before.

Since v0.6.0 a news item, person or event that is no longer public stops a due send as well. That is a check of the send's own rather than a rule, recorded as `send.content_public`; see [Dispatchers](Dispatchers.md#scheduled-sends).

When a send is due, a rule sees the campaign as it was frozen and the lists as they are now ([Dispatchers](Dispatchers.md#the-flow)).

## Reference

- [Reference](Reference.md): the `preflight` limits.
- [Dispatchers](Dispatchers.md): the gate a dispatcher runs behind.
