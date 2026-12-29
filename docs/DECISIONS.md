# Decision log

The canonical record of **why** this repository is the way it is: the reasoning and the **rejected alternatives** behind decisions that have closed. It is the guard against silently relitigating a settled decision.

**Consult it before acting.** Before proposing a change, reopening a question, or picking an approach, check here first: the path under consideration may already be a decided-and-recorded one, or an explicitly rejected one. If it is, follow the record (or make the case to revisit it); do not quietly re-decide.

**When a seam closes, record the verdict in both places.** Capture the *what*, *why* and rejected alternatives **here** (the cross-ticket index) **and** in the GitHub issue's `## Decision` section (the per-ticket record), keeping the two in sync. This file does not replace the issue tracker, which stays the system of record for a single ticket's status.

See the [`design-decision-forks`](../.claude/rules/design-decision-forks.md) rule for how a fork is surfaced and driven to resolution before its verdict lands here.

## How to add an entry

Oldest first, one entry per closed decision, so **a new entry is appended to the end of the file**. Keep it terse; the issue carries the depth. Each entry is preceded by exactly one blank line, which `.claude/skills/decision-log/scripts/check-decision-log-order.mjs` enforces along with the date order. The file is marked `merge=union` in `.gitattributes`, so two branches that each append an entry merge without a conflict.

```markdown
## YYYY-MM-DD: <short decision title> (<#issue or area>)

**Decision.** <what was decided, in a sentence or two>

**Why.** <the reasoning that settled it>

**Rejected.** <the alternatives considered, and why each lost>

**Companion.** <link to the GitHub issue holding the full reasoning>
```

---

## 2026-07-30: A closed set of templates, with no raw-HTML block (inherited from `UAMS-Web/uams-statamic#177`)

**Decision.** A campaign is written on one of a closed set of templates, each a blueprint with a curated list of email blocks. No block takes HTML, and the compiled HTML is built from the add-on's partials on each compile and never stored on the entry. This add-on inherits the decision from the program it was built for.

**Why.** Every guarantee the compiler and the preflight gate give (mail-client-safe markup, the required footer, the brand) holds only while nothing reaches the email except through them. One block that takes HTML is a way around all of them.

**Rejected.** A custom-HTML block behind a permission: such an escape hatch becomes the usual path within months and voids every guarantee. Free-form blocks with lint warnings: nothing is enforced, which is the problem the add-on replaces.

**Companion.** `UAMS-Web/uams-statamic#177`, *Settled decisions*.

## 2026-07-30: The add-on stores no subscriber address (inherited from `UAMS-Web/uams-statamic#177`)

**Decision.** The sending service is the subscriber system of record. The add-on keeps list metadata only, never a subscriber's address, in entries, files, the cache or logs. A pending signup lives only in its signed confirmation link (the 2026-12-24 entry for #19).

**Why.** One custodian of personal data is one to secure and audit. Statamic stores entries as files, often in a git repository, where an address would be copied into every clone and kept in the history.

**Rejected.** A database of subscribers in the application: a second custodian of personal data to secure and audit. Subscribers as Statamic entries: puts patients' and donors' addresses in a version-controlled repository, which disqualifies it for a health system.

**Companion.** `UAMS-Web/uams-statamic#177`, *Settled decisions*.

## 2026-07-30: Tracking is aggregate-only by default (inherited from `UAMS-Web/uams-statamic#177`)

**Decision.** Opens and clicks are counted per campaign, not per recipient. Per-recipient tracking needs a recorded justification, and is refused outright on patient-facing templates.

**Why.** Rates answer whether a campaign worked without learning that a named person opened a message about a specific condition. A 2024 court ruling narrowed one federal theory of identification through tracking technologies; it does not cover a per-recipient pixel tied to a named reader, so the default stays stricter than that floor (the issue below cites the case).

**Rejected.** Per-recipient tracking by default: a real exposure on health content. No tracking at all: leaves the question of whether a campaign worked unanswerable.

**Companion.** `UAMS-Web/uams-statamic#177`, *Settled decisions*; the dispatcher contract carries it as a rule ([Dispatchers](wiki/Dispatchers.md)).

## 2026-10-14: Started from the add-on template (repository setup)

**Decision.** This repository started from `UAMS-Web/statamic-addon-template`. It starts with the template's copy of the synced files, which gets no updates until the repository is added to the sync in `UAMS-Web/uams-claude-skills`. It has no `LICENSE`, and `composer.json` has no `license` field.

**Why.** The template is itself a sync target (`UAMS-Web/uams-claude-skills#466`), so "Use this template" copies what its last sync left, and the first sync of the new repository brings those copies up to date. The license waits on the general decision from UAMS legal in `UAMS-Web/uams-statamic#261`.

**Rejected.** Copying a license from an existing add-on: legal has not decided which license applies.

**Companion.** `UAMS-Web/uams-statamic#261`.

## 2026-12-05: A template repository skips the wiki currency check (#134)

**Decision.** `publish-wiki.yml` runs `check-wiki-current.mjs` before publishing, except where `github.event.repository.is_template` is true.

**Why.** The template's `docs/wiki/` pages are skeletons that hold placeholder text on purpose, so the check would fail every publish there. A generated repository is not a template, so its copy of the workflow runs the check with no edit. If the field were ever absent from the event, the check would run, which fails the publish and leaves the wiki as it was.

**Rejected.** A condition on the repository name: a rename of the template's name through a generated repository's files could carry the skip into it. Filling in the skeletons so that they pass: the placeholder text is what an add-on replaces. Removing the step from the template's copy: the add-ons would not inherit it.

**Companion.** `UAMS-Web/statamic-addon-template#134`.

## 2026-12-14: The `statamic/cms` floor is `^6.43.2` (#197)

**Decision.** `composer.json` requires `statamic/cms` `^6.43.2`, as every repository of the organization does.

**Why.** `uams-web/patches-statamic-cms` pins an exact 6.43 release and the version in use is 6.43 or later. Under `^6.35`, only the `Compatibility (lowest statamic/cms)` job installed the older releases, resolving to the oldest one the constraint allowed; every other job and `composer.lock` ran 6.43.

**Rejected.** Keeping `^6.35`: it promised compatibility with 6.35 through 6.42, which only the lowest-version job installed and no site of the organization runs, while the patched and deployed releases are 6.43 or later.

**Companion.** `UAMS-Web/statamic-addon-template#197`.

## 2026-12-14: Pest also runs on Windows (#201)

**Decision.** The chain's `pest` job runs on `windows-latest` as well as `ubuntu-latest` (`windows-jobs: pest`). No job runs on macOS, and every other job stays on Linux. Add-ons already generated from the template keep their own workflow.

**Why.** Two failures of parallel Pest workers happen only on Windows (`UAMS-Web/aether-logo-list#89`, `UAMS-Web/aether-multisite-forms#126`), and Ubuntu cannot reproduce either.

**Rejected.** Linux only, which leaves both guards untested where they matter. Windows and macOS legs: no failure that only macOS shows is on record.

**Companion.** `UAMS-Web/statamic-addon-template#201`.

## 2026-12-23: The add-on's name, namespace and starting revision (#1)

**Decision.** The package is `uams-web/aether-email-builder`, its display name `Aether Email Builder`, and its namespace `UAMSWeb\Aether\EmailBuilder`, mapped to `src/`. It started from the add-on template at `1c96701`, which the first commit of #1 records. The README tests that pin the template's own instructions were removed with the template's README; the tests that pin what any add-on's README states stay.

**Why.** Every add-on in the Aether ecosystem sits under `UAMSWeb\Aether\`, and no package owns an email family level, so the product sits directly under it. The template's README tests check text that only the template's README carries.

**Rejected.** A family level such as `UAMSWeb\Aether\Email\Builder`: no second email package exists to share it. Keeping the template's README text so its tests pass: the README would describe the template, not the add-on.

**Companion.** `UAMS-Web/aether-email-builder#1`.

## 2026-12-23: The email sets live in a registry of the add-on's own (#4)

**Decision.** The email sets are registered with the page builder's `BlockRegistry` class, but in an instance the add-on owns (`EmailSets`), read by the add-on's own `aether_email_content` Bard fieldtype. The handles carry an `email_` prefix, and `email_blocks.disabled` leaves a set unregistered.

**Why.** The page builder's fieldtypes read the one registry the container shares, and `BlockRegistry` at `v0.9.1` has no notion of where an entry may be used, so a set registered there is offered in every page's article field. A separate instance keeps email sets out of page content with no page builder change. The separate instance still applies the page builder's `sets.disabled` list, and the prefix keeps a page set handle a host turns off, such as `image`, from turning off an email set.

The email content field also preloads each set's new values and defaults on a saved blueprint, where Bard would otherwise leave them out. The editor would then add a set through Statamic's replicator set endpoint, which reads only the sets written in the blueprint file, and this field's sets are not written there. The image set takes an image URL rather than an asset, because a field built for every set's preload needs an asset container, and the add-on cannot name one a host has.

**Rejected.** Registering on the shared registry: every page would offer the email sets. Adding a scope to `BlockRegistry` in `uams-web/aether-page-builder`: it changes another package for a need only this add-on has so far, and this add-on would wait on that release.

**Companion.** None.

## 2026-12-23: Templates are campaign blueprints written from a registry (#5)

**Decision.** An `EmailTemplateRegistry` holds each template's handle, label, layout view, allowed sets and profile name, checked at registration against the sets the email content field offers. The add-on writes one blueprint per template to a directory of its own and serves that directory as the campaign collection's blueprint namespace, so the collection's blueprint picker is the template picker. Each blueprint's content field is the `aether_email_content` field with an `allowed_sets` list. The add-on reads `email_blocks.disabled` when it registers, so a template registered from any provider's `boot()` can be checked; the configured templates and then the built-in ones are registered after every provider has booted, and the files are written once every add-on has booted. The built-in `newsletter` allows the sets still on, so turning a set off never stops the boot. The field narrows what the editor offers, not what Bard saves, so the compiler must not trust a saved set to be allowed.

**Why.** Statamic lists a collection's blueprints from YAML files only, so a registry-built blueprint has to be a file to be offered when a campaign is created, and a namespace directory keeps the files out of the host's own `resources/blueprints`. Statamic then reads the collection's blueprints from that directory instead of `resources/blueprints/collections/<collection>/`, which the README states. Narrowing the one email content field keeps a single fieldtype behind every template. The namespace lookup fails with `Undefined array key 0` on Statamic before 6.45.0 (statamic/cms#15880); the add-on's own tests apply `uams-web/patches-statamic-cms`, as its sibling add-ons do, and the README names the patch for a host on an older release.

**Rejected.** A fallback blueprint (`Blueprint::setFallback`): it serves one blueprint per collection, not one per template. Writing into the host's `resources/blueprints`: it puts files the add-on rewrites into the host's repository. A host can still override a template's blueprint at `resources/blueprints/vendor/collections/<collection>/<handle>.yaml`, which Statamic reads before the namespace directory; that is the host's own choice and is accepted. Raising the Statamic floor to 6.45.0: that move is not this add-on's to make alone.

**Companion.** None.

## 2026-12-23: The add-on is licensed under MIT (#29)

**Decision.** The add-on is licensed under the MIT license, copyright 2026 UAMS Web Services: a `LICENSE` file at the root, `"license": "MIT"` in `composer.json`, and the README's license line.

**Why.** The project owner ruled on 2026-12-23 that the Aether add-ons use the MIT license, which settles for this repository the license the template left undeclared. The text matches `UAMS-Web/aether-sso`'s, licensed the same way in `UAMS-Web/aether-sso#25`.

**Rejected.** Waiting on `UAMS-Web/uams-statamic#261`: the ruling covers the Aether add-ons.

**Companion.** None.

## 2026-12-23: The compiler's mail-client layer: Antlers partials, an inliner, and a checked palette (#6)

**Decision.** `EmailCompiler` renders each block through its set's Antlers partial as table rows, arranges them in the template's layout view, wraps them in one shared document, and writes the light styles inline with `tijsverkoyen/css-to-inline-styles`, keeping only the media queries in the head. Colors come from an `EmailPalette` of named tokens with a light and a dark value each, refused when a text pair falls below 4.5:1 in either mode. The compiled email carries its size in bytes. The layer lands before the rest of the compiler (#17), which adds the brand values, footer, plain-text part and preflight checks on top of it.

**Why.** Each workaround lives in one partial or the wrapper, so no block repeats it. The inliner is the one Laravel's mail already uses, so it is locked already and moves nothing; the add-on declares it because it calls it. Checking contrast when the palette is built means no compiled email can use a pair that fails in either mode.

**Rejected.** MJML: it needs Node, and a closed set of templates does not need a general compiler (#17 says the same). Styles written by hand in each partial: the colors would repeat in every partial and the dark-mode overrides could drift from them. A VML button for Outlook: a bordered link in a `bgcolor` cell renders there without one.

**Companion.** None.

## 2026-12-24: Campaign brand values come from a resolver the host can replace (#17)

**Decision.** A campaign's header and footer (logo lockup, site name, parent entity, postal address, profile notices) come from a `BrandResolver` given the sending site and the template. The add-on binds `ConfigBrandResolver`, which reads the `brand` config; a host binds its own to read its globals or organization entries. The compiler takes no brand value from the campaign, the plain-text part is written from the same blocks as the HTML part, and neither part is stored on the entry. The unsubscribe link's address is a configured placeholder for the sending service to fill.

**Why.** Where a site keeps its brand values is the host's business: the UAMS site keeps them in its multisite globals and brand organization entries, which an add-on cannot assume. A resolver is the same seam #12 chose for preflight rules, so the host's provider registers both. Taking nothing from the campaign is what makes the footer impossible to remove from a campaign.

**Rejected.** Reading the UAMS globals directly: it ties a public add-on to one host's blueprints. Brand fields on the campaign blueprint: any field an editor can fill is a field that can override the lockup or blank the address. Storing the compiled HTML on the entry: a stored-HTML field is a raw-HTML block by another name (#17).

**Companion.** The host's resolver for the UAMS sites is host work, with its preflight pack (UAMS-Web/uams-statamic#2341).

## 2026-12-24: Preflight rules are packs the host adds to (#12, #17)

**Decision.** `CampaignPreflight` checks a campaign against the rules on the `PreflightRules` singleton and returns blockers and warnings, each naming its rule and citing its authority. A rule implements `PreflightRule`; a set of them implements `RulePack`. The add-on adds its generic pack (postal address, unsubscribe link, alt text, subject and preheader hygiene, heading order, image-to-text ratio), with limits from the `preflight` config; a host adds its own from its provider's `boot()`. A campaign that cannot be read or compiled is a blocker, not an exception; one that does not compile is still checked, so the editor sees why beside the other findings.

**Why.** #12 chose rule packs: rules such as list provenance are logic rather than values, and one organization's policy does not belong in a public add-on. Turning a compile failure into a blocker keeps one place, the preflight result, where an editor learns why a campaign cannot be sent.

**Rejected.** Configuration only, with every rule in the add-on and the host setting values (#12): rules such as list provenance for health data are logic, not values, so they would still live in the add-on. All rules in the add-on, tuned for one institution (#12): it puts one organization's policy in a public repository and leaves the add-on unusable by anyone else. Rules for contrast, body text size and tap target: the palette and the layout already guarantee them, so a rule could never fire.

**Companion.** The host's pack for the UAMS sites, UAMS-Web/uams-statamic#2341.

## 2026-12-24: A campaign is previewed on the add-on's own Control Panel page (#17)

**Decision.** A campaign is previewed on a Control Panel page the add-on serves, opened by a **Preview email** entry action. The page shows the saved campaign's preflight result, its compiled email in a sandbox frame, and its plain-text part, to a user who may view the entry.

**Why.** It works in any host with no route on the campaign collection and no host setup, and needs no Control Panel JavaScript: the page is Blade, and it opens from Statamic's entry actions menu.

**Rejected.** Statamic's live preview targets: live preview shows only for a collection that has a route, so each host would have to give campaigns a route, and published campaigns would get a page on the site. Giving the collection a route with the add-on's own page only as a later follow-up: it makes the preview depend on host setup first. Hooking the page into live preview where a host does give the collection a route, which would also show unsaved changes, is a separate, later ticket.

**Companion.** The preview toolbar (widths, dark mode, download) is #7.

## 2026-12-24: Rendered email is checked by browser screenshots in the gate, and in real clients at release (#13)

**Decision.** The gate screenshots each golden compiled email in Chromium at a phone and a desktop width, in light and dark mode, and fails when a screenshot differs from its baseline (#42). Once the test-send action exists (#8), the release owner sends a test message to a short list of real client accounts and records the result (#43). A paid rendering service is bought only when a template change needs real client coverage, and the first rendering defect found in Outlook for Windows or Gmail is the trigger.

**Why.** Screenshots are automated, free, and catch a layout or dark-mode palette change the byte-for-byte golden files cannot show as drawn. The services priced on 2026-12-24 (Mailgun Inspect from $99 a month for 1,000 previews, Mailosaur's preview add-on from $25 a month, Litmus unpublished) cost a subscription for coverage not yet needed.

**Rejected.** A paid rendering service from the start: a monthly subscription and an external dependency on every release before any template needs it. Playwright alone: Outlook for Windows and Gmail would go unchecked forever.

**Residual.** Until a real client is used, rendering defects in Outlook for Windows, Gmail's rewriting and clipping, and forced dark-mode inversion go unseen.

## 2026-12-24: The add-on ships the Sendy and Laravel mailer dispatchers only, behind a documented contract (#14)

**Decision.** The add-on ships and tests two dispatchers: Sendy for list campaigns (#18) and the Laravel mailer for one-off sends (#21). Every dispatcher keeps one documented contract (the wiki's Dispatchers page): it receives a frozen send record after the preflight gate and approval, sends it unchanged, returns the service's reference, and reports a refused or uncertain failure. A host or a later release can add a service to that contract without changing the add-on.

**Why.** Sendy is the subscriber system of record the first organization already runs, and the mailer covers the one-off sends that today leave through a desktop client with no gate. Keeping the gate outside the dispatcher means no service can bypass it.

**Rejected.** An export-only package, which downloads the compiled files: it lets a campaign leave the app without the preflight gate. API dispatchers for Mailchimp and Constant Contact: each brings its own list, suppression and campaign model, and an API that changes, and no organization has asked for one yet.

**Residual.** When a second organization asks for another service, the choice is revisited against its real requirements.

## 2026-12-24: The preview toolbar is links, and the frame forces the scheme chosen (#7)

**Decision.** The preview page's choices (email or plain text, desktop or mobile width, light or dark) are links that carry the choice in the query string, rendered by the server, so the page runs no script of its own. The framed email turns its dark-mode media query on for dark and off for light, so the frame shows the chosen scheme whatever the viewer's own setting. Mobile is 375 pixels, below the email's 620-pixel breakpoint.

**Why.** Statamic compiles a Blade page as a Vue template and drops a script in it, so a scripted toolbar would mean a Vue component and a rebuilt bundle for three choices that a link already makes keyboard operable and accessibly named. A frame left to the viewer's preference showed the dark email under the Light choice for anyone whose browser prefers dark.

**Downloads.** The compiled HTML and text download whatever the preflight result, each stamped as a preview: a banner in the HTML like the test send's, a notice before the text, and the sample unsubscribe address in place of the placeholder in both. Josh ruled on this on #7, against the export-only path the #14 entry rejected; the stamping is shared with the test send.

**Rejected.** A Vue component with tabs and a resizable frame: more code and a build step, for no choice a link cannot make. Setting `color-scheme` on the frame element to reach the email's media query: browsers differ on whether a framed document follows it, and the server-side switch is the same in every browser. Downloading only when preflight has no blockers: reviewers of a draft could not download it. Downloading the files unchanged: a campaign could leave the app without the preflight gate.

## 2026-12-24: A pending signup lives in its signed confirmation link, not in Sendy (#19)

**Decision.** A signup form submission sends a confirmation email compiled by the campaign compiler, in the sending site's brand, and sends nothing to Sendy. The address, the list handles and the consent record travel only inside the confirmation link, encrypted and HMAC-signed with the application key and expiring. Pressing Confirm on the link's page subscribes the address through Sendy's `/subscribe` with `silent=true`, writing the consent record (submission and confirmation times, site, list IDs) to configured Sendy custom fields and the source page and IP address to Sendy's own `referrer` and `ipaddress`. Until #18's list registry exists, a form's lists are checked against a configured allow-list. Sendy's `gdpr` flag is left unset. Josh ruled on this on #19.

**Why.** Sendy's API documents no way to hold an unconfirmed subscriber without sending Sendy's own confirmation email; its one double opt-in control, `silent`, skips confirmation. Holding the pending state in the link keeps the confirmation email under the compiler's guardrails, stores no address in the add-on, and makes it impossible for an unconfirmed address to receive a send, whatever a Sendy list's settings.

**Also.** Opening the confirmation link shows a page whose button confirms, so a mail scanner that opens every link cannot confirm an address. An unsubscribe link unsubscribes on a `POST` with no form token, the RFC 8058 one-click target; opening it shows a page whose button sends that `POST`.

**Rejected.** Subscribing to a Sendy double opt-in list at submission: Sendy then sends its own confirmation email, which the compiler and its guardrails never touch, and the guarantee that no unconfirmed address is sent to would depend on each list's settings in Sendy.

**Residual.** The address sits encrypted inside the emailed link until the link expires.

## 2026-12-25: The Sendy dispatcher hands merge tags to Sendy, and names its campaign by the send record (#18)

**Decision.** `SendyDispatcher` turns each merge placeholder whose tag `sending.sendy_merge_fields` maps to a Sendy field into Sendy's tag for that field with the tag's fallback (`[FirstName,fallback=there]`), and fills each other tag once, from values frozen with the send or the tag's fallback. It titles the Sendy campaign `<title> [send <record>]` and returns that title as the send's reference. Aggregate-only tracking is Sendy's anonymous tracking (`2`).

**Why.** The add-on stores no subscriber, so it cannot fill a value per recipient for a list send: Sendy, which holds the subscribers, must. Sendy's create answer carries no campaign ID, so the title is the only handle by which a person finds the send in Sendy.

**Rejected.** Filling every tag with its fallback before handing the campaign to Sendy: every recipient would be greeted as `there`. Requiring a host to map every tag: a tag such as `site_name` has one value for the whole send and needs no Sendy field.

**Residual.** Sendy adds the unsubscribe headers itself and its API sets none, so a test cannot show that a Sendy send carries `List-Unsubscribe` and `List-Unsubscribe-Post`; only a real send can.

## 2026-12-25: The health-privacy sending rules belong to the host's rule pack, not the add-on (#18)

**Decision.** The add-on ships the dispatcher seam, the `campaign_lists` registry, freezing on dispatch, approval with no self-approve, the sender DNS check, the complaint-rate block and aggregate-only tracking by default. It exposes each list's registry entry (with any field a host adds to the list blueprint, such as `provenance` or `authorization_basis`) and the campaign entry to rule packs. The patient-derived list without an `authorization_basis`, the purpose-versus-provenance cross-check, the 164.514(f) fundraising opt-out and blocking per-recipient tracking on patient-facing templates are rules in the host's pack (`UAMS-Web/uams-statamic#2418`).

**Why.** #12 placed one organization's policy in a pack the host owns, so the add-on stays usable by any sender; these four rules encode UAMS's HIPAA policy.

**Rejected.** Building the four rules in the add-on: it would put one organization's health-privacy policy into a general add-on and contradict #12.

**Residual.** Whether Sendy adds `List-Unsubscribe` and `List-Unsubscribe-Post` is checked on a real install in #81.

## 2026-12-25: A one-off send keeps its pasted addresses in the send store until dispatch, and checks and leaves every list of its site (#21)

**Decision.** The addresses pasted for a one-off send are kept on the send disk, not on the campaign entry. The approval covers them, they are frozen with the send, and once the send is dispatched they are reduced to a count and a hash. Before the mailer sends, each address is checked against every registered list of the campaign's site, and one that is unsubscribed, bounced or complained on any of them is dropped and counted. The unsubscribe link in a one-off unsubscribes the address from all of that site's registered lists.

**Why.** The campaign entry is kept in git, where an address would stay in the history for good. Checking every list of the site honors anyone who opted out of anything that site sends, and a one-off has no list of its own to leave.

**Rejected.** Entering the addresses only at send time, which leaves them outside the approval, so the approver would not see who gets the email. Keeping them on the campaign entry, which puts them in git. One configured suppression list per site, which misses a person who left only one of the site's lists.

## 2026-12-25: The add-on keeps a one-off recipient's opt-out as a hash of the address, per site (#21)

**Decision.** Following a one-off send's unsubscribe link records the opt-out on the send disk as a file named by the SHA-256 of the lowercased address, under the campaign's site, holding no address; it then leaves the site's registered lists in Sendy, resolved as they are when the link is followed. Before the mailer sends, suppression drops every address with that record without asking Sendy, then checks the rest against the site's lists.

**Why.** Most pasted recipients are on none of the site's lists. Sendy answers an unsubscribe from a list the address is not on with "Email does not exist.", so leaving the lists recorded nothing, the page still said the person was unsubscribed, and the next one-off to paste them would have sent again. The record needs no setup, stores no plain address, and keeps Sendy as it is for list members.

**Rejected.** A per-site opt-out list in Sendy, subscribed then unsubscribed: it needs a list per site set up in Sendy and the registry, and briefly subscribes a person who never agreed to it, which can start the welcome and follow-up emails Sendy sends to new subscribers. Leaving it as built: the opt-out silently fails for non-members.

**Residual.** The hash of a known address can be recomputed, so the record shows whether a given address opted out to anyone who can read the send disk. The record is kept for good, since it has to outlive every send.

## 2026-12-25: A sent campaign's archive page is its frozen email, at an address made before the send (#20)

**Decision.** The archive address is the sending site's address, `archive.path` and the campaign's entry identifier. It is compiled into the email as the view-in-browser link, so the approval covers it. The page shows the newest send of the campaign that has gone out, from that send's frozen HTML with the preheader, the web version line and the unsubscribe line removed and shared merge values filled. One-off sends have pages as list sends do, as decided on #21. A host puts the page in its own shell with `archive.layout`.

**Why.** The link must be in the email before there is a send record, so the address cannot depend on one. Reading the frozen HTML rather than compiling again is what keeps the page equal to what was sent. The unsubscribe link is one recipient's and does not belong on a public page.

**Rejected.** An address per send, which needs the send's identifier inside the message it freezes, and so a compile after approval. Saving the page as a file at dispatch, which would need rebuilding when the host's shell changes. Compiling the entry again on each view, which would show later edits. Using Sendy's `[webversion]`, which is hosted by Sendy outside the site and does not exist for a one-off.

**Residual.** A campaign sent twice has one address, showing the newest send. The email's head styles (the narrow-screen and dark-mode rules) are not carried into the page. Deleting the campaign entry takes the page down; retention is UAMS-Web/uams-operations#361. A send left uncertain gets no page even where the service did send it.

## 2026-12-25: The add-on ships the news, people and events sets, and a host can replace where each reads from (#20)

**Decision.** `email_news`, `email_people` and `email_events` are add-on sets with one email-safe partial and one `ContentSource` contract. News and people read a configured entries collection by default; a host may register its own source for any set. A set with no usable source is not offered, so events has none until a host registers one. What a set lists is read when the campaign is compiled, so the approval covers it and the send freezes it. The handles follow the add-on's `email_` prefix rather than the longer block names written on #20.

**Why.** The add-on owns the markup, the absolute and tagged addresses and the freeze; the host owns where its data lives. This is the seam the add-on already uses for brand values and preflight rules.

**Rejected.** Generic configuration of collections and fields only, which does not fit an events feed and grows a field mapping with each host. The host registering whole sets, which leaves the ticket's sets out of the add-on and repeats them in every host. Reading content at dispatch, after approval, which would send what nobody reviewed.

**Residual.** The default sources apply Statamic's published status and the sending site only; a host with its own visibility or syndication rules registers its own source. A post published after approval voids the approval of a campaign listing the newest.

## 2026-12-25: A send is published only when the email it froze links to its archive page (#20)

**Decision.** A send is listed for the archive when its frozen HTML carries the view-in-browser row, and the page shows the send that went out last, by scheduled time or dispatch time.

**Why.** A send compiled while the archive was off had no link and no approval covering publication, so turning the archive back on must not publish it. A scheduled send handed over earlier can go out after an immediate one.

**Rejected.** Listing every dispatched send and checking only the current config. Showing the send handed over last.

**Residual.** A schedule cancelled inside the sending service still publishes at its time, since the add-on is not told.

## 2026-12-26: The add-on ships the campaign collection, and a site's own collection of that handle wins (#93)

**Decision.** The add-on wraps the site's collection repository so that the campaign collection (`campaign_collection`) exists, titled from its handle, in every site and with no route, whenever the site has none of that handle. Every read asks the site's repository first, and everything else, saving included, goes to it unchanged, so saving the shipped collection's settings writes the site's own file, which then wins.

**Why.** A site that requires the add-on can author and preview a campaign with no setup, and the add-on writes nothing into the site to get there. It wraps whatever repository is bound rather than replacing Statamic's, so a site that binds its own is wrapped the same way; that has not been tried with a database driver.

**Rejected.** The host registering the collection through a provider, ruled out on #93. Writing `content/collections/<handle>.yaml` when the add-on boots, which changes the site's content on every install and is the fallback the ruling kept only for an add-on that cannot ship one.

**Residual.** The list collection (`list_collection`) is still created by the site (shipped since #94). The shipped collection has no route, so live preview stays off until the site gives it one. Saving its settings the first time writes the site's file without Statamic's collection-created events, since the collection already exists. The Control Panel cannot create a collection of that handle; the site replaces the shipped one by saving its settings or adding the file. Deleting it deletes its entries, and the shipped collection then returns, empty.

## 2026-12-26: The add-on ships the list collection the same way as the campaign collection (#94)

**Decision.** The list collection (`list_collection`) is shipped by the same wrapper as the campaign collection: it exists, in every site and with no route, whenever the site has none of that handle, and a site's own collection of that handle wins. Both shipped collections are titled from their handles in headline case.

**Why.** The add-on already owns the list blueprint and the sending behavior that reads the lists, so it owns the collection that holds them, and a fresh site needs no setup step before a campaign can pick a list.

**Rejected.** The site keeping to create the list collection: two rules for two collections, and a step repeated on every site.

**Residual.** The residuals recorded for the campaign collection on #93 apply to the list collection too. A site benefits only after a release and a lock update in the host.

## 2026-12-26: The add-on holds every scheduled send itself and checks it again when it is due (#103)

**Decision.** A scheduled list send waits in the site's queue until its time, as a scheduled one-off already did, and Sendy is then told to send at once. The job runs the preflight before dispatching, on the campaign as frozen and on the lists, settings and rules as they are; a blocker is recorded with its rule and authority, and nothing is dispatched. A sender, a list or a covered list field that is no longer as approved is a blocker too. Scheduling is refused where the queue cannot hold the job. A waiting send is canceled on the campaign, which gives its approval back. A host names the campaign and list fields its rules read (`PreflightRules::covers()`), and an approval covers their values.

**Why.** A list's standing can change between the approval and the send time, and only the add-on can run the host's rules. Checking the frozen campaign keeps what was approved and what is checked the same.

**Rejected.** Handing a scheduled list send to Sendy at once, as before, and checking it only then: a change after the hand-over is not caught. Checking the campaign as it stands when due: an edit nobody approved could clear a blocker. Covering every host field in the approval without naming them: any edit, such as to a note, would void it.

**Residual.** A scheduled send depends on a running queue worker, and goes out late when the worker was down. It no longer appears in Sendy before it goes out. A list send already handed to Sendy by an earlier release goes out from there unchecked, and a one-off an earlier release scheduled cannot be canceled and is checked against the campaign as it is. A check that cannot be made when the send is due, such as a failed DNS lookup, stops the send for good rather than being tried again.

## 2026-12-27: A due send asks each content source whether what it lists is still public (#114)

**Decision.** `ContentItem` carries an optional identifier, frozen with the send. When a scheduled send is due, each source that implements `ChecksListedContent` is asked about each frozen item, and an item that is no longer public blocks the send, named in its record. The interface is optional, and a source without it works as before with its items unchecked. Whoever scheduled a send is emailed when it is stopped before anyone could receive it.

**Why.** What a set lists is read once, at the compile, so a post unpublished while a send waited still went out. A person is needed to correct and approve the campaign again, and at that hour nobody is looking at the send record.

**Rejected.** Comparing the frozen list with a fresh one: a set of the newest posts changes whenever something is published, and that is no reason to stop a send. Compiling again without the item: it would send what nobody approved. Adding the method to `ContentSource`: every host's source would stop loading on the upgrade. Finding an item by its address: an address can change while the item stays public.

**Residual.** A host's source is not checked until it implements the interface. A send frozen by an earlier release has no identifiers, so its items are not checked. An item that changed its address while the send waited goes out with the old one. A send left `uncertain` is not reported by email. The default sources still know nothing of page protection, so an entry protected while a send waits goes out, as it could be listed in the first place.

## 2026-12-27: An uncertain scheduled send emails whoever scheduled it, once and with its own wording (#115)

**Decision.** A scheduled send that ends `uncertain` emails the person who scheduled it, through the notice of #114 with a separate email: it may have gone out, look in the named service, do not send again until that is known. It goes out once for each send, and leaves out the service's answer.

**Why.** An uncertain send is the one that most needs a person, and the first email says that nobody received the campaign, which could be false here. A queue can fail a job it takes for dead while that job still runs, so both can report the same send.

**Rejected.** One email with a changed sentence: the two ask for opposite things, sending again or not. Repeating the service's answer: it is another system's text, and the send record and the log hold it.

**Residual.** Where the queue fails a job that then finishes well, the email has gone out although the record ends as sent. Where that job then ends in a clear refusal, the email of #114 follows, which corrects the first. A job that gives up because another run holds the send is only logged.

## 2026-12-27: Every send reports how it ended, and a rejection cancels what waits (#130, #131)

**Decision.** The emails of #114 and #115 also go to the person who sends a campaign at once. Rejecting a campaign cancels its sends that still wait, scheduled or in the queue, and emails whoever made them the reason. The check made when a send is due also stops a campaign rejected since.

**Why.** A send made at once also runs in the queue, so the person at the screen reads only that it was queued. A reviewer who rejects a campaign means that it should not go out.

**Rejected.** Refusing to reject a campaign while a send waits: the reviewer may lack the permission to cancel one. Holding the rejection until a send that has started ends: nothing can take that send back, so the message says that it may still go out.

**Residual.** A campaign sent at once, then approved and sent again, keeps no list of the earlier send. If that one is still queued when the campaign is rejected, the check when it is due stops it. If it is being handed over at that moment, the reviewer is not told.

## 2026-12-28: A long one-off send is documented first, then sent as one job per batch (#129)

**Decision.** The wiki first says how to set the queue worker's time limit and `retry_after` for the largest one-off. One job per batch then replaces the single job, and each batch records its progress so that the counts add up.

**Why.** Batching removes the fault: a site that ignores the limits can no longer cut a long one-off off partway. The note covers the gap until batching ships. A longer limit on the job alone is not enough, because past `retry_after` a second worker takes the job for dead while it still runs.

**Rejected.** Documenting the limits only: a long one-off is still cut off where a site ignores them. Batching only: it leaves no interim note.

**Residual.** How each site runs its queue is not measured. A synchronous queue meets the web request's own limit instead.

**Companion.** [#129](https://github.com/UAMS-Web/aether-email-builder/issues/129); built under #144 and #145.
