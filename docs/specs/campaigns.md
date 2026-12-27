# Campaigns: content model, compiler contract and preflight rules

This is the companion #17 asks for. It describes what a campaign holds, what compiling one promises, the preflight rules a campaign is checked against before it is sent, and its preview.

## Content model

- **Collection.** Campaigns are entries of one collection, `campaigns` by default (`campaign_collection`). The add-on ships the collection, titled from its handle, in every site and with no route, unless the site has its own of that handle, which it then keeps; either way the add-on serves its blueprints (#93).
- **One blueprint per template.** Each registered email template is a blueprint of the collection. Its fields are `title` (required, for the Control Panel), `subject` (required, the subject line), `preheader` (the preview text after the subject) and `email_builder` (the content).
- **Content.** `email_builder` is an `aether_email_content` field: rich text with the template's email sets. A save holding a set the template does not allow is refused, naming the set. The rich text offers bold, italic, links and lists only.
- **No raw HTML.** There is no set that takes HTML, and the campaign stores no compiled HTML. The rich text's HTML is written by the editor, never typed.
- **Images.** An image set needs an absolute `http` or `https` address, or an asset from the configured image container, and alternative text unless it is marked decorative; a save without either is refused. With a container configured, an asset from any other container, or a file that is not a JPEG, PNG or GIF, is refused at save.

## Compiler contract

`CampaignCompiler::compile(Entry $entry): CompiledCampaign` reads the entry's template from its blueprint, its content, subject and preheader (a localization inherits these from its origin), and its site. `compileBlocks()` is the same without the entry: given the template, blocks, brand values, subject, preheader and language, it always returns the same parts. It reads no request state, except that a site whose URL is relative takes its address from the request (see [Web version and archive](#web-version-and-archive)).

The result carries:

| Part | What it holds |
| --- | --- |
| `subject` | The subject field, or the title when the subject is blank. |
| `preheader` | The preheader field. |
| `html` | The HTML document and its size in bytes (`CompiledEmail`), with the header, the blocks and the footer. |
| `text` | The plain-text part, written from the same blocks. |

Compiling refuses, with an `InvalidArgumentException` naming the problem:

- an entry whose blueprint is not a registered template, or whose blueprint was removed;
- a block that is not a set the template allows;
- rich text holding an element other than a paragraph, line break, bold, italic, link or list, which content saved outside the editor could carry;
- an image with no alternative text that is not marked decorative;
- an image whose asset is no longer in the configured container, or a GIF or SVG whose container has no public URL;
- a button address that is not absolute `http`, `https` or `mailto`, or an image or logo address that is not absolute `http` or `https`.

## Content sets

`email_news`, `email_people` and `email_events` list content from a `ContentSource`, registered by set handle on the `ContentSources` singleton. `CampaignCompiler::read()` asks the source for the sending site's items and writes them into the block, so everything after it, the link pass, both parts, preflight and the approval's fingerprint, sees one fixed list, and the frozen send holds it. When a scheduled send is due, a source that implements `ChecksListedContent` is asked whether each frozen item is still public, and one that is not blocks the send. `compileBlocks()` takes a block with its `items` already in it. Item addresses get the campaign's UTM values. Compiling refuses a content set with no usable source.

## Header and footer

The header and footer come from the `BrandValues` the bound `BrandResolver` returns for the site and template. No campaign field reaches them.

| Place | What it shows |
| --- | --- |
| Above the header | A **View this email in your browser** link to the campaign's archive page, unless the archive is off. |
| Header | The site's logo lockup when it has one, the site's name, and the parent entity's lockup or name for a site that is part of one. |
| Footer | The notices the template's profile calls for, the site's name and postal address, and an unsubscribe link whose address is the `unsubscribe_placeholder`. |

The text part carries the same: the web version line, then the site and parent names, and the notices, name, address and unsubscribe placeholder last.

A site with no postal address compiles with the address left out. Sending such a campaign is what the preflight gate blocks, naming where the address is kept (`BrandValues::$postalAddressSource`).

## Text part

| Block | Text |
| --- | --- |
| Rich text | Its text, each link followed by its address (absolute, with the campaign's UTM values) in parentheses, list items marked `- `. |
| Heading | Its text. |
| Text | Its paragraphs. |
| Button | `Label: address`, with the address as the link pass writes it. |
| Image | Its alternative text in brackets; nothing for a decorative image. |
| Divider | A line of ten hyphens. |
| Spacer | Nothing. |
| News, People, Events | The heading, then each item's title, date or place, summary and address. Nothing when the set lists nothing. |

## Web version and archive

Each sent campaign has a public page. Its address is the sending site's address, then `archive.path` (`email-archive`), then the campaign's entry identifier, so it is known before the send: compiling writes the **View this email in your browser** link above the header and at the top of the text part, and an approval covers it. `archive.enabled` set to `false` writes no link and serves no page. A site whose URL is relative takes its host from the request that compiled the email, so give a sending site an absolute URL.

- **When there is a page.** Once a send of the campaign has gone out: `sent` or `queued`, or `scheduled` and past its send time. An unsent or approved campaign, a refused or uncertain send, and a deleted campaign have none. Where a campaign was sent more than once, the newest send that has gone out is shown. A one-off send has a page as a list send does.
- **What it shows.** The frozen HTML of that send, never a new compile, so editing the campaign, its brand values or a list afterward changes nothing. The preheader, the web version line and the unsubscribe line are left out, and a merge tag shows the value everyone was sent, or its fallback. The email's `<head>` styles are not carried into the page; its inline styles are.
- **Address.** The page answers only at its own site's host and path, and is not found anywhere else.
- **Shell and metadata.** `archive.layout` names the view the page is shown inside, a host's own Antlers layout, which prints `{{ template_content }}` and, in its head, `{{ archive_head }}`: the canonical link, the description and the OpenGraph tags. `title`, `description` and `canonical_url` are passed to it too. With no layout named, the add-on's plain one is used. Nothing asks a search engine not to index the page.

A preview or a test send carries the same link, which is not found until the campaign is sent.

## Preflight

`CampaignPreflight::check(Entry $entry): PreflightResult` reads the campaign, compiles it, and runs every registered rule. `checkSource()` does the same for a `CampaignSource` without an entry. A rule implements `PreflightRule::check(PreflightCampaign $campaign): array`, returning a list of `Finding`s: empty when the campaign passes. A `PreflightCampaign` holds the source (template, blocks, brand values, subject, preheader, language), the compiled parts (null when the campaign does not compile) and the entry (null without one); `profile()` is the template's preflight profile, so a rule can apply only to some templates.

A `Finding` names its rule, its severity (`blocker` or `warning`), a message saying what to fix, and the authority the rule enforces; none may be blank. `PreflightResult` lists them in the order the rules ran, splits them with `blockers()` and `warnings()`, says whether the campaign may be sent with `passes()` (true when nothing blocks), and gives plain data with `toArray()`.

A `PreflightCampaign` also carries the unsubscribe placeholder the compiler writes. Rules are registered on the `PreflightRules` singleton. The add-on adds its generic pack; a host adds its own rules or `RulePack`s from its provider's `boot()`, after the generic ones. A rule that throws is a defect in the rule, and the exception is not caught.

### Rule catalog

Each rule's identifier, severity and authority. A campaign that cannot be read, or does not compile, gets one blocker with the compiler's message, under `campaign.readable` or `campaign.compiles`; the rules still run on a campaign that does not compile, and a rule needing the compiled parts passes it by.

| Rule | Severity | Checks | Authority |
| --- | --- | --- | --- |
| `generic.postal_address` | blocker | The sending site has a postal address, naming where to add one (the brand values' source) when it has none. | CAN-SPAM Act, 15 U.S.C. 7704(a)(5)(A)(iii) |
| `generic.unsubscribe` | blocker | The compiled HTML part links to the unsubscribe placeholder exactly once, and the text part carries it exactly once: a second is a content link sent to the placeholder. | CAN-SPAM Act, 15 U.S.C. 7704(a)(3) and (a)(5)(A)(ii) |
| `generic.links` | blocker | Each link, read as the link pass writes it, has an address; is not a `javascript:`, `vbscript:` or `data:` address; is an absolute https, `mailto:` or `tel:` address, an anchor or a sending-service placeholder; and carries no per-recipient value (a `[...]` tag, a merge placeholder or a `{{` tag). A rich-text link to an entry that is not published is blocked too. Each finding names the block. | RFC 3986 section 4.3; OWASP XSS Prevention Cheat Sheet; aggregate-only tracking (#18) |
| `generic.links` | warning | A web link is HTTPS. | RFC 2818 |
| `generic.link_text` | warning | Link and button text says where it goes: not empty, and not text such as "click here", "here" or "read more". | WCAG 2.1 SC 2.4.4, level A (Section 508, through WCAG 2.0) |
| `generic.alt_text` | blocker | Every image block not marked decorative has alternative text, and no rich text holds an image; one finding per image block, and one per rich-text block holding images. | WCAG 2.1 SC 1.1.1, level A (Section 508, through WCAG 2.0) |
| `generic.subject` | blocker | The subject is not blank, and does not start with `RE:`, `FW:` or `FWD:`. | CAN-SPAM Act, 15 U.S.C. 7704(a)(2), for the prefix |
| `generic.subject` | warning | The subject is no longer than `subject_max_length` (60) characters, and not all capitals. | Email guardrail catalog (#16) |
| `generic.preheader` | warning | The preheader is not blank, and no longer than `preheader_max_length` (100) characters. | Email guardrail catalog (#16) |
| `generic.heading_order` | warning | No heading skips a level going down, such as a level 3 heading after a level 1, reading each level as the compiler renders it (level 2 when missing or not `h1` to `h3`). | WCAG 2.1 SC 1.3.1, level A |
| `generic.content` | warning | Each content set lists something, and none of its picks is left out for not being published on the sending site. | Email guardrail catalog (#20) |
| `generic.image_text_ratio` | warning | The text outside the images has at least `words_per_image` (50) words for each image. Words are counted from the text part without link and button addresses, each Chinese or Japanese character counting as one. | Email guardrail catalog (#16) |
| `generic.message_size` | warning | The compiled HTML is under 90% of the 102 KB at which Gmail cuts a message off. | Email guardrail catalog (#134) |
| `generic.image_weight` | warning | Each image picked from the container is no heavier than `image_max_bytes` (1,000,000), or `animated_image_max_bytes` (1,000,000) for an animated GIF, by the size of its uploaded file; one finding per image, naming the asset and its size in bytes. A GIF is animated when it names the NETSCAPE2.0 looping extension or has more than one frame control block. A still image is resized before it is sent, so its uploaded size is an upper bound. An image given by URL is not checked. | Email guardrail catalog (#11) |

Three items of the guardrail catalog hold by construction, so no rule checks them: text contrast (`EmailPalette` refuses a pair below 4.5:1 in either mode), the body text size (16px, fixed in the layout) and the button's tap target (fixed padding). Brand, sender-domain, health-privacy, nondiscrimination and list-provenance rules encode one organization's policy and belong in the host's pack (#12).

## Preview

The add-on's **Preview email** entry action, offered on one campaign entry at a time to a user who may view it, opens the campaign's preview page in the Control Panel at `cp/aether-email-builder/campaigns/{id}/preview`. It needs no route on the campaign collection, so it works in any host.

- **Who can see it.** A Control Panel user for whom `can('view', $entry)` holds (Statamic's entry policy: a super user, or one who may view or edit the collection's entries in the entry's site). Any other Control Panel user gets a 403 (a user who may not use the Control Panel is turned away by Statamic before the page, and a signed-out one sent to sign in), and an id that is not an entry of the campaign collection a 404.
- **What it shows.** The campaign as last saved: the preflight result, then the subject and the compiled HTML part in a sandbox frame, then the plain-text part. When the campaign does not compile, only the preflight result, whose `campaign.compiles` blocker says why. Every value is escaped, and sits inside `v-pre`, because Statamic compiles a Blade page's markup as a Vue template.
- **The framed email.** Served at `.../preview/email` with `Content-Security-Policy: default-src 'none'; img-src http: https: data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'`, `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: no-referrer`, so the email runs no script and remote images learn no Control Panel address.

### Live preview targets

Where the campaign collection has a route, Statamic's live preview offers three more targets beside the entry, which show the editor's unsaved changes (#40). Statamic offers live preview only for a collection with a route, so on a host without one they never appear and nothing about the preview page changes.

- **Addresses.** `Email`, `Plain text` and `Preflight`, at `{action}/aether-email-builder/preview/{email,text,preflight}`, where `{action}` is Statamic's action route prefix (`/!` by default); an empty prefix is left out rather than written as a protocol-relative address. They run with no session, so the token in the address is not stored as the previous URL.
- **Access.** A target answers only a `token` that is a live preview token (`Statamic\Tokens\Handlers\LivePreview`) holding an entry of the campaign collection, and is not found otherwise. The token is a bearer token, valid for an hour after the editor's last change, as for Statamic's own live preview.
- **Unsaved values.** Statamic keeps the editor's unsaved values on the cached entry as supplements, which `augmentedValue()` reads and `value()` and `get()` do not; the compiler reads a supplement before the saved value. A host preflight rule reading `$campaign->entry` reads the saved values: read `$campaign->source`, or the supplement first.
- **Parts.** The email and text show each merge tag with its sample value, as the page does. A campaign that does not compile shows the preflight result in place of either.
- **Headers.** As the framed email's, without `frame-ancestors`, since the Control Panel framing a target may be on another origin: `Content-Security-Policy: default-src 'none'; img-src http: https: data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'`, `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: no-referrer`.
