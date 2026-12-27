# Aether Email Builder

A Statamic add-on (`uams-web/aether-email-builder`) for building email campaigns: email-safe HTML assembled from page builder blocks, with preflight checks, preview and test sends.

## Status

The add-on registers its starting email sets, the field that offers them, and the email templates a campaign is built from. It compiles a campaign to its HTML and plain-text parts, checks it against the preflight rules, previews it, mails it as a test to a few addresses, and, once someone other than its author approves it, sends it to Sendy lists. The features are tracked in [the issues](https://github.com/UAMS-Web/aether-email-builder/issues), and this README describes each one once it exists.

## Requirements

PHP 8.4 or later and Statamic 6.43.2 or later, matching `composer.json`. `tests/Unit/ReadmeTest.php` fails when these drift from it. The add-on requires [`uams-web/aether-page-builder`](https://github.com/UAMS-Web/aether-page-builder), which Composer installs with it.

## Installation

```bash
composer require uams-web/aether-email-builder
```

The service provider is discovered through `extra.laravel.providers`. To change the add-on's settings, publish its config file:

```bash
php artisan vendor:publish --tag=aether-email-builder-config
```

## How it works

A campaign is an entry in the campaign collection, written on one of a closed set of **email templates**. Each template allows a list of **email sets**, the blocks the campaign's content is built from: headings, text, buttons, images, dividers, spacers, and lists of news, people and events pulled from the site, with no block that takes HTML. The compiler turns those blocks into one email-safe HTML document and a plain-text part on each compile, adds the sending site's header and footer, and stores nothing on the entry. **Merge tags** put a value for each recipient into the text, filled at send time. **Preflight** rules check the compiled campaign, and its blockers stop a send; a dispatcher hands a campaign that passed to the sending service.

The add-on sits between three neighbors, and leaves each its own job:

- [`uams-web/aether-page-builder`](https://github.com/UAMS-Web/aether-page-builder) supplies the block registry and Bard field machinery the email sets are built on. The email sets live in a registry of this add-on's own, so a page never offers an email block and a campaign never offers a page block.
- **The host site** may replace the campaign collection the add-on ships with its own, and owns its brand values (through the `brand` config or its own `BrandResolver`), any policy-specific preflight rules, and its own templates and merge tags.
- **The sending service** (Sendy, or the host's mailer) owns the subscriber lists, suppression, bounces and the send itself. The add-on keeps no subscriber list: the only addresses it stores are those pasted for a one-off campaign, until a send hands them to a dispatcher or someone removes them, and a hash of each address that opted out of one-off sends. It reaches a service only through a dispatcher.

The wiki covers each part:

- [Email sets](https://github.com/UAMS-Web/aether-email-builder/wiki/Email-sets): the blocks, the image set and its asset container, and turning a set off.
- [Email templates](https://github.com/UAMS-Web/aether-email-builder/wiki/Email-templates): the template registry, adding a template, and what the compiled output carries.
- [Merge tags](https://github.com/UAMS-Web/aether-email-builder/wiki/Merge-tags): the registered tags, and adding one.
- [Preflight](https://github.com/UAMS-Web/aether-email-builder/wiki/Preflight): the rules, and how a host adds its own.
- [Dispatchers](https://github.com/UAMS-Web/aether-email-builder/wiki/Dispatchers): the contract a sending service's dispatcher keeps.

## Campaigns

A campaign's blueprint carries a title, a **Subject**, a **Preheader** and its **Content**. The content's rich text offers bold, italic, links and lists only; headings, images and the rest come from the email sets. Compiling refuses rich text holding any other element, such as an image saved outside the editor, so every image is a set with alternative text.

`UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler::compile($entry)` compiles a campaign entry to its subject, preheader, HTML part and plain-text part. Both parts come from the same blocks on every compile, and nothing is stored on the entry. The header and footer come from the sending site, never from the campaign, so no campaign field can change them:

- a **View this email in your browser** link above the header opens the campaign's [archive page](#archive), unless the archive is off;
- the header carries the site's logo lockup and name, and its parent entity's lockup or name when it is part of one;
- the footer carries the notices the template's profile calls for, the site's name and postal address, and an unsubscribe link whose address is the sending service's placeholder (`unsubscribe_placeholder`, `[unsubscribe]` by default, the placeholder Sendy uses).

The add-on reads these brand values from the `brand` config. A host that keeps them elsewhere binds its own `UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver`:

```php
// config/aether-email-builder.php
'brand' => [
    'default' => [
        'logo_url' => 'https://example.com/email/logo.png',
        'parent_name' => 'Example University',
        'postal_address' => "100 Main Street\nSpringfield, AR 72000",
        'notices' => ['patient' => ['Example Health does not discriminate on the basis of race, color, national origin, age, disability or sex.']],
    ],
    'sites' => [
        'clinic' => ['logo_url' => 'https://example.com/email/clinic.png'],
    ],
],
```

A site with no postal address compiles with the address left out, and the preflight check blocks the campaign.

## News, people and events

Three email sets list content the site already holds, so a newsletter is assembled by choosing rather than copying. Each takes a heading, and lists what is picked, in order, or else the newest of the sending site. Each item is linked by its absolute address with the campaign's UTM values. What a set lists is read when the campaign is compiled and is part of what is approved and sent, so editing a post afterward changes neither the sent email nor its archive page. A post published after approval changes what a "newest" set lists, which voids the approval.

News and people read the collections the `content` config names; a set whose collection does not exist is not offered. The default sources list only published entries of the sending site, and know nothing of a site's own visibility or syndication rules, page protection included: a site with such rules binds its own source. Events has no default, and is offered once the host registers one:

```php
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;

// In the host's service provider's boot()
$this->app->make(ContentSources::class)->register('email_events', new LiveEventsSource);
```

A source implements `UAMSWeb\Aether\EmailBuilder\Content\ContentSource`: whether it is usable, the fields an editor chooses with, and the items for a sending site. One that implements `ChecksListedContent` instead is also asked, when a scheduled send is due, whether each item is still public.

## Links

Compiling a campaign runs one pass over its links before either part is written, so the HTML and plain-text parts carry the same addresses:

- A relative link, and a link to an entry (which Bard writes as the entry's path), becomes an absolute address on the sending site.
- Every web link gets the campaign's UTM values: `utm_source` and `utm_medium` from the campaign's **Campaign tracking** fields, or from the `links` config when they are blank (`newsletter` and `email`), and `utm_campaign` from its field or the campaign's slug. A link that already sets a UTM parameter keeps its own value. A button's **Campaign tracking** toggle turns them off for that button.
- No per-recipient value is ever added. The sending service's placeholders, such as `[unsubscribe]`, anchors and `mailto:` and `tel:` links are left as they are.

The `generic.links` preflight rule blocks a link with no address, a script address, an address that is not absolute https, `mailto:` or `tel:`, one carrying a per-recipient value, and a rich-text link to an entry that is not published, naming the block. It warns on an `http:` link. `generic.link_text` warns on link and button text such as "click here" that does not say where the link goes.

## Preview

A campaign entry's actions include **Preview email**, which opens the campaign's preview page in the Control Panel. The page shows the campaign as last saved:

- **Preflight**: every blocker and warning, with its rule and authority;
- **Email**: the subject, then the compiled HTML part framed with no scripts, or its plain-text part.

A toolbar above the email chooses what it shows. Each choice is a link, so the toolbar works from the keyboard and needs no script:

- **Show**: the framed email, or the plain-text part;
- **Width**: desktop, the full width of the preview column, or mobile, 375 pixels, narrower than the email's 620-pixel breakpoint;
- **Color scheme**: light or dark. The frame shows the scheme chosen whatever the viewer's own setting, by turning the email's dark-mode styles on or off;
- **Download**: the compiled HTML and the plain-text part as files named from the campaign's slug (`spring-news.html`, `spring-news.txt`, or `campaign` when there is no slug), offered whatever the preflight result. Each file is stamped as a preview so it cannot go out as the campaign without the preflight gate: the HTML carries a preview banner like the test send's, the text starts with a preview notice, and both carry the sample unsubscribe address (`https://unsubscribe.example.invalid/test`) in place of the placeholder. The dark-mode styles are left to the reader's client.

A campaign that does not compile shows only its preflight result, which says why. The page is at `cp/aether-email-builder/campaigns/{id}/preview` and needs no route on the campaign collection. Only a user who may view the entry can open it. The framed email is served with a content security policy that runs no script, sends no referrer, and is never cached, in a frame whose sandbox allows nothing. The page shows the campaign as last saved.

### Live preview

Where the host gives the campaign collection a route, Statamic's live preview shows a campaign beside the editor as it is typed, unsaved changes included, and the add-on adds three targets to it:

- **Email**: the compiled HTML part, each merge tag showing its sample value;
- **Plain text**: the plain-text part, the same way;
- **Preflight**: every blocker and warning, with its rule and authority. A campaign that does not compile shows this in place of the email or text.

Statamic offers live preview only for a collection with a route, so without one the targets never appear and the preview page above is the preview. The targets are at `/!/aether-email-builder/preview/{email,text,preflight}`, under Statamic's action route prefix, and answer only the live preview token the Control Panel adds to their address, for an entry of the campaign collection. That token is a bearer token, valid for an hour after the editor's last change, as for Statamic's own live preview. Each target is served with the framed email's content security policy (with no `frame-ancestors`, since the Control Panel framing it may be on another origin), sends no referrer, is never cached, and starts no session, so the token in its address is not stored as the previous URL.

## Test send

A campaign entry's actions include **Send test email**, which mails the campaign, as last saved, to the addresses typed into its form: the signed-in user's own by default, and at most five (`test_send.max_recipients`). It sends through the host's configured mailer, never to a list, and sends each address its own message, so no recipient sees the others.

The message is marked as a test so it cannot be mistaken for a real send:

- its subject starts with `[Test] `;
- its HTML part has a banner at the top of the campaign, after the hidden preheader where there is one, so an inbox still shows the preheader;
- its plain-text part is the campaign's own.

The unsubscribe placeholder, which the sending service fills for a real send, is filled with a sample address in a reserved domain (`https://unsubscribe.example.invalid/test`). Each merge tag shows its sample value.

A test writes nothing: the campaign is not saved and no send is recorded. A campaign with preflight blockers can still be tested; one that does not compile is refused with the reason. When the mailer fails, the editor is told so plainly and the mailer's own error goes to the site's log.

The action needs the **Send campaign test emails** permission (`send campaign test emails`, in the role editor's Email Builder group) as well as viewing the campaign; a super user has it. Each user may send ten tests an hour (`test_send.per_hour`); a test past the limit is refused with the minutes left, and one of which the mailer sent nothing does not count. When the mailer fails partway, the message says how many went, and the test counts. The action runs only on entries in the campaign collection.

```php
// config/aether-email-builder.php
'test_send' => [
    'max_recipients' => 5,
    'per_hour' => 10,
],
```

## Archive

A sent campaign has a public page at `<sending site's address>/email-archive/<campaign id>`, which the email links to. It shows the email as it was frozen for the send, so later edits do not change it, without the preheader and the unsubscribe line. A campaign that has not been sent has no page, and a scheduled one has none before its time.

**Every sent campaign is public at that address, one-off sends to pasted addresses included.** The address holds the campaign's identifier and nothing links to it but the email, but anyone who has it can read the page, and a search engine may index it. Turn the archive off where that is not wanted.

```php
// config/aether-email-builder.php
'archive' => [
    'enabled' => true,
    'path' => 'email-archive',
    'layout' => 'layout', // your site's Antlers layout; null for the add-on's plain page
],
```

A host layout prints `{{ template_content }}`, and `{{ archive_head }}` in its `<head>` for the canonical link and the OpenGraph tags.

## Dispatchers

A dispatcher hands a checked, compiled campaign to a sending service, after the preflight gate, approval and freezing. The add-on ships and tests exactly two:

- **Sendy**: creates and sends the campaign through a Sendy install's API, to Sendy lists ([#18](https://github.com/UAMS-Web/aether-email-builder/issues/18));
- **Laravel mailer**: sends a one-off campaign through the host's configured mailer, to a set of addresses ([#21](https://github.com/UAMS-Web/aether-email-builder/issues/21)).

No other dispatcher is shipped. A campaign is sent with the **Approve campaign** and **Send campaign** actions, each behind its own permission (`approve campaigns`, `send campaigns`); nobody who has saved a campaign can approve it, and any change to what would be sent needs approving again. A scheduled campaign waits in the site's queue until its time, is checked again then, and can be canceled until then (**Cancel scheduled send**). The contract a dispatcher keeps, so a host can add another service without changing the add-on, is on the wiki's [Dispatchers](https://github.com/UAMS-Web/aether-email-builder/wiki/Dispatchers) page.

## Signup forms and subscriber pages

`{{ campaigns:form lists="news|events" }}` renders a subscription form for lists on the signup allow-list. It takes `lists` (handles separated by `|` or `,`), `name` (whether to ask for a name, default true) and `button` (the button's label). The form carries Laravel's form token, which Statamic's static cache replaces on each page it serves, as it does for Statamic's own forms, so the form works on a statically cached page.

The signup is double opt-in, and the add-on stores no address at any step:

1. A submission is checked (a valid address, lists on the allow-list, an empty honeypot field, a per-IP rate limit), then the add-on mails a confirmation email compiled by the campaign compiler in the sending site's brand. Nothing reaches Sendy. A filled-in honeypot is answered as a sent signup and sends nothing, and so is a signup for an address that already had `per_recipient` valid signup attempts in the past hour, from any IP address. That limit is keyed on an HMAC of the lowercased address under the application key, so the cache holds no address. It counts each literal address, so `reader+news@example.org` is counted apart from `reader@example.org`. Because an attempt over the limit is answered as sent, anyone who submits an address that many times stops its owner signing up for the rest of the hour, with no sign why; and an attempt over the limit answers faster than one that compiles and sends an email. Both are accepted in exchange for a page that never says whether an address was limited.
2. The email's button is a signed, expiring confirmation link carrying the address and lists encrypted. Its page has a Confirm button, so a mail scanner that opens the link confirms nothing.
3. Confirming subscribes the address in Sendy, single opt-in, with the consent record: the submission and confirmation times, site and list IDs in the Sendy custom fields `consent_fields` names, and the source page and IP address in Sendy's `referrer` and `ipaddress`. A list on which the address has bounced, soft bounced or complained is skipped, as is one Sendy refuses the address on (`Email is suppressed.` or `Invalid email address.`); the page names the lists joined and those the address cannot join, and logs nothing, since no retry changes it. A failure on our side, such as Sendy being unreachable, logs an error and names any list already joined before asking the reader to use the link again.

The email's footer link cancels the signup, which only says so: nothing was kept.

The preference center and the unsubscribe landing are reached by signed links that `UAMSWeb\Aether\EmailBuilder\Signup\SubscriberLinks` builds for an address the caller knows (`preferences()` and `unsubscribe()`). An unsubscribe link unsubscribes on a `POST` with no form token, so it is the target of a mail client's one-click unsubscribe (RFC 8058); opening it shows a page whose button sends that `POST`. Every public page carries the sending site's brand, from the same brand resolver the compiler uses, and a changed or expired link gets a branded page saying so.

No signup is taken until Sendy's address and API key are set:

```php
'signup' => [
    'sendy_url' => env('AETHER_EMAIL_BUILDER_SENDY_URL'),
    'sendy_api_key' => env('AETHER_EMAIL_BUILDER_SENDY_API_KEY'),
    'lists' => [
        'news' => ['id' => 'the list ID Sendy shows under View all lists', 'label' => 'Monthly news'],
    ],
    'template' => 'newsletter',
    'confirm_hours' => 48,
    'link_days' => 365,
    'honeypot' => 'aeb_website',
    'per_minute' => 5,
    'per_recipient' => 3,
    'consent_fields' => [
        'submitted_at' => 'SignupSubmittedAt',
        'confirmed_at' => 'SignupConfirmedAt',
        'site' => 'SignupSite',
        'lists' => 'SignupLists',
    ],
],
```

Create each consent field on the Sendy list, or set its part to `null`. Send the confirmation email through a mailer that sends at once: a queued mail is stored, address and all, until it is sent.

## License

MIT. See [`LICENSE`](LICENSE).

## Development

Developing against a host application is covered in [the development guide](docs/DEVELOPMENT.md), and the Packagist and Marketplace steps in [the submission checklist](docs/SUBMISSION.md). `composer ci` runs the whole gate.

## Namespace

The add-on owns the `UAMSWeb\Aether\EmailBuilder` prefix, mapped to `src/`.
