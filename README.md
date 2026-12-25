# Aether Email Builder

A Statamic add-on (`uams-web/aether-email-builder`) for building email campaigns: email-safe HTML assembled from page builder blocks, with preflight checks, preview and test sends.

## Status

The add-on registers its starting email sets, the field that offers them, and the email templates a campaign is built from. It compiles a campaign to its HTML and plain-text parts, checks it against the preflight rules, previews it, and mails it as a test to a few addresses; it sends nothing to a list yet. The features are tracked in [the issues](https://github.com/UAMS-Web/aether-email-builder/issues), and this README describes each one once it exists.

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

## Email sets

The add-on registers six email sets: `email_heading`, `email_text`, `email_button`, `email_image`, `email_divider` and `email_spacer`. The **Email Content** fieldtype (`aether_email_content`, a Bard field) offers them, and only them. They are kept in a registry of the add-on's own rather than the page builder's shared one, so a page builder field on a page never offers an email set.

Each set's fields are the fieldset `aether-email-builder::<handle>`, and each renders through the view `aether-email-builder::email.sets.<handle>`. A host overrides a view by placing its own copy at `resources/views/vendor/aether-email-builder/email/sets/<handle>.antlers.html`.

The image set takes the address of a hosted image, its alternative text, and a **Decorative** toggle. A decorative image adds nothing a reader needs: its alternative text is written empty on purpose, so screen readers skip it, and the text part leaves it out. Any other image needs alternative text to save.

To pick images from an asset container instead, name it as `email_blocks.image_container`. The set then offers an asset field on that container in place of its URL field, and the compiler sends each image at the width it is shown at:

- The image must be a JPEG, PNG or GIF; any other file, an SVG included, is refused at save.
- A JPEG or PNG is resized by Glide to the content column's 536 pixels, or its own width when narrower, with a 2x source (`srcset`) for high-density screens when the image is wide enough to give one. Both addresses are under the sending site's address.
- A GIF is sent as uploaded from the container's public URL, since resizing keeps only an animated GIF's first frame, so a container holding GIFs needs public URLs.
- The image carries `width`, `height` and `border="0"` attributes, which Outlook reads, and a style that keeps its shape on a narrow screen. An image given by URL has no known height, so only its width is written.

- The URL field stays when no container is named, because on a host with more than one container an asset field naming none cannot load, and with it the whole email content field.
- A setting that names no existing container also keeps the URL field, and is logged once as a warning naming the value.
- The swap is made each time the field loads; the fieldset itself keeps its URL field, so a host's own version of it keeps its other fields, and saving it in the Control Panel saves no asset field.
- Every image needs an asset from the container to save, so one saved with a URL before the container was named is picked again; until then it still compiles from its URL. An asset from another container is refused at save, naming it.
- A campaign whose image is no longer in the container is refused when it is compiled, naming the image and the setting.

```php
// config/aether-email-builder.php
'email_blocks' => [
    'image_container' => 'email_images',
],
```

To turn a set off, list its handle in the published config. A handle listed in the page builder's `aether-page-builder.sets.disabled` list is turned off here too, because the registry applies that list to every instance:

```php
// config/aether-email-builder.php
'email_blocks' => [
    'disabled' => ['email_spacer'],
],
```

## Email templates

A template names what a campaign may contain and how it is laid out: a handle, a label, a layout view, the email sets it allows, and a preflight profile name. The add-on ships one, `newsletter`, which allows every email set. Its layout view is `aether-email-builder::email.layouts.newsletter`.

Each template is served as a blueprint of the campaign collection, `campaigns` by default (`campaign_collection` in the config), so a new campaign starts by picking its template, and its **Content** field (`email_builder`) offers exactly the template's sets. Create the collection in your site; the add-on supplies only its blueprints, which it writes to `storage/framework/aether-email-builder/blueprints` (`template_blueprint_directory`) and rewrites from the registry whenever they differ. Each file it writes starts with a marker line, and it removes only marked files whose template is gone. Because the add-on serves the collection's blueprints from that directory, Statamic no longer reads `resources/blueprints/collections/campaigns/`; a site that overrides a template's blueprint places it in `resources/blueprints/vendor/collections/campaigns/`, which then bypasses the template's set list.

A site adds a template in the config, or from a provider's `boot()`:

```php
// config/aether-email-builder.php
'templates' => [
    'event' => [
        'label' => 'Event invitation',
        'layout' => 'emails.layouts.event',
        'sets' => ['email_heading', 'email_text', 'email_button'],
        'profile' => 'default',
    ],
],
```

```php
app(\UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry::class)
    ->register('event', 'Event invitation', 'emails.layouts.event', ['email_heading', 'email_text', 'email_button']);
```

A template registered from a provider's `boot()`, or in the config, under the handle `newsletter` replaces the add-on's own. The add-on's `newsletter` allows the email sets still on, and is left out when every set is off. A set a site's template names must be an email set the field offers: an unknown set, or one turned off by either disabled list, stops the boot with a message naming the set. The field offers only a template's sets, and a save holding any other set fails with a message naming it. `php artisan aether-email-builder:templates` lists each template with its layout view and allowed sets.

On a site running a Statamic release before 6.45.0, the campaign collection's blueprints fail to load with `Undefined array key 0` unless the site applies the patch in [`uams-web/patches-statamic-cms`](https://github.com/UAMS-Web/patches-statamic-cms) (`statamic-blueprint-namespace-slash.patch`, upstream statamic/cms#15881).

## Compiled output

`UAMSWeb\Aether\EmailBuilder\Compiler\EmailCompiler` turns a template's blocks into one HTML document with the known mail-client workarounds applied in one place:

- a shared wrapper with the document type, `lang`, the viewport meta tag, a hidden preheader and `role="presentation"` layout tables;
- a 600px container, and any row of columns, held for Outlook's Word engine by a ghost table in conditional comments;
- a button drawn as a link in a table cell whose color Outlook reads from `bgcolor`, with no background image;
- the `color-scheme` and `supported-color-schemes` meta tags, and a `prefers-color-scheme: dark` block with the palette's dark values;
- every light style written inline, so a client that strips the head keeps them; the head keeps the media queries and the `color-scheme` declaration.

A button's address must be an absolute `http`, `https` or `mailto` address, and an image's an `http` or `https` one; any other is refused, so a `javascript:` link cannot reach the output. The compiled email reports its size in bytes, and whether it is near the 102 KB at which Gmail clips a message. An image must have alternative text, both when a campaign is saved and when it is compiled, unless it is marked decorative.

The palette has a light and a dark value for each token. A site overrides any of them in the config; a palette in which text, a heading or a link on the surface, or button text on the button, falls below a 4.5:1 contrast in either mode is refused:

```php
// config/aether-email-builder.php
'palette' => [
    'light' => ['link' => '#0b5394', 'button' => '#0b5394'],
    'dark' => [],
],
```

## Campaigns

A campaign's blueprint carries a title, a **Subject**, a **Preheader** and its **Content**. The content's rich text offers bold, italic, links and lists only; headings, images and the rest come from the email sets. Compiling refuses rich text holding any other element, such as an image saved outside the editor, so every image is a set with alternative text.

`UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler::compile($entry)` compiles a campaign entry to its subject, preheader, HTML part and plain-text part. Both parts come from the same blocks on every compile, and nothing is stored on the entry. The header and footer come from the sending site, never from the campaign, so no campaign field can change them:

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

## Links

Compiling a campaign runs one pass over its links before either part is written, so the HTML and plain-text parts carry the same addresses:

- A relative link, and a link to an entry (which Bard writes as the entry's path), becomes an absolute address on the sending site.
- Every web link gets the campaign's UTM values: `utm_source` and `utm_medium` from the campaign's **Campaign tracking** fields, or from the `links` config when they are blank (`newsletter` and `email`), and `utm_campaign` from its field or the campaign's slug. A link that already sets a UTM parameter keeps its own value. A button's **Campaign tracking** toggle turns them off for that button.
- No per-recipient value is ever added. The sending service's placeholders, such as `[unsubscribe]`, anchors and `mailto:` and `tel:` links are left as they are.

The `generic.links` preflight rule blocks a link with no address, a script address, an address that is not absolute https, `mailto:` or `tel:`, one carrying a per-recipient value, and a rich-text link to an entry that is not published, naming the block. It warns on an `http:` link. `generic.link_text` warns on link and button text such as "click here" that does not say where the link goes.

## Merge tags

A campaign greets each recipient by name with a merge tag, written in any text of its content as `{{ first_name }}` (the spaces are optional). The add-on registers two, both non-clinical:

| Tag | Value | Fallback |
| --- | --- | --- |
| `{{ first_name }}` | The recipient's first name. | `there` |
| `{{ site_name }}` | The name of the site the campaign is sent from. | `us` |

Saving a campaign whose title, subject, preheader or content uses a tag that is not registered fails, naming the tag and the field, so no email goes out with a tag nobody fills; so does a tag in a link's address, where a recipient's value would change the link. Compiling turns each registered tag into one placeholder, `%%merge:first_name%%`, in the subject, preheader, HTML part and plain-text part of the frozen message. The send fills every placeholder once per recipient through `MergeTagRegistry::fill()`, escaping the value in the HTML part; a recipient with no value for a tag gets the tag's fallback, never an empty string. The preview, its downloads and a test send show each tag's sample value.

A host adds a tag from its own provider's `boot()`, with a handle, a description, a sample and a fallback:

```php
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTag;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;

app(MergeTagRegistry::class)->register(new MergeTag('department', "The recipient's department.", 'Cardiology', 'your department'));
```

The placeholders are the add-on's own, so neither the sending service nor Antlers reads them. Two links are the sending service's instead and pass through the compiler untouched: the footer's unsubscribe link, whose address is `unsubscribe_placeholder` (`[unsubscribe]`, Sendy's), and a view-in-browser link, for which the add-on writes no placeholder; Sendy's `[webversion]`, written in a campaign's text, reaches Sendy as written.

## Preflight

`UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight::check($entry)` checks a campaign before it is sent. The result lists **blockers**, which stop a campaign being sent, and **warnings**; each names its rule, says what to fix, and cites the authority the rule enforces. A campaign that cannot be read gets one blocker giving the reason; one that does not compile gets a blocker giving the reason, beside everything else the rules found.

The add-on's generic rules apply to any sender: a postal address, exactly one unsubscribe link, links a reader can follow, descriptive link text, alternative text on every image not marked decorative, heading order, subject, preheader and image-to-text hygiene, and the weight of each image picked from the container. The `preflight` config sets the limits they warn at. The rule catalog is in [`docs/specs/campaigns.md`](docs/specs/campaigns.md#preflight).

Rules that encode one organization's policy, such as its brand, sender domains or health-privacy rules, belong to the host. A rule implements `PreflightRule`, returning a `Finding` for each problem; a pack implements `RulePack`. The host adds them in its service provider's `boot()` method:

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

// In the host's service provider
public function boot(): void
{
    $this->app->make(PreflightRules::class)->add(new NoPatientTemplateWithoutNotice);
}
```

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

The unsubscribe placeholder, which the sending service fills for a real send, is filled with a sample address in a reserved domain (`https://unsubscribe.example.invalid/test`). The add-on has no merge tags yet.

A test writes nothing: the campaign is not saved and no send is recorded. A campaign with preflight blockers can still be tested; one that does not compile is refused with the reason. When the mailer fails, the editor is told so plainly and the mailer's own error goes to the site's log.

The action needs the **Send campaign test emails** permission (`send campaign test emails`, in the role editor's Email Builder group) as well as viewing the campaign; a super user has it. Each user may send ten tests an hour (`test_send.per_hour`); a test past the limit is refused with the minutes left, and one the mailer failed to send does not count. The action runs only on entries in the campaign collection.

```php
// config/aether-email-builder.php
'test_send' => [
    'max_recipients' => 5,
    'per_hour' => 10,
],
```

## Dispatchers

A dispatcher hands a checked, compiled campaign to a sending service, after the preflight gate, approval and freezing. The add-on ships and tests exactly two:

- **Sendy**: creates and sends the campaign through a Sendy install's API, to Sendy lists ([#18](https://github.com/UAMS-Web/aether-email-builder/issues/18));
- **Laravel mailer**: sends a one-off campaign through the host's configured mailer, to a set of addresses ([#21](https://github.com/UAMS-Web/aether-email-builder/issues/21)).

No other dispatcher is shipped. Neither is released yet, so the add-on sends nothing today. The contract a dispatcher keeps, so a host can add another service without changing the add-on, is on the wiki's [Dispatchers](https://github.com/UAMS-Web/aether-email-builder/wiki/Dispatchers) page.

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
