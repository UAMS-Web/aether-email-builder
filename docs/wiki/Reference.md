The add-on's settings and the field it adds. Set them in `config/aether-email-builder.php`, which `php artisan vendor:publish --tag=aether-email-builder-config` copies to the host.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `email_blocks.disabled` | a list of email set handles | `[]` | Each listed set is not registered, so the Email Content field does not offer it. |
| `email_blocks.image_container` | an asset container handle, or `null` | `null` | The container the image set picks from, in place of its image URL field. The image must be a JPEG, PNG or GIF. A JPEG or PNG is resized to the column width with a 2x source; a GIF is sent from the container's public URL. Since v0.2.0. |
| `campaign_collection` | a collection handle | `campaigns` | The campaign collection, which the add-on ships unless the site has one of that handle; its blueprints are the registered templates. |
| `templates` | templates by handle, each with `label`, `layout`, `sets` and an optional `profile` | `[]` | Each is registered beside the add-on's `newsletter` template. |
| `brand.default`, `brand.sites.<handle>` | `logo_url`, `logo_alt`, `parent_name`, `parent_logo_url`, `postal_address` (text or a list of lines), `notices` (paragraphs by template profile) | `[]` | The sending site's header and footer values; a site's entry overrides the defaults. The site's name is written under the logo, in emails and on the signup and preferences pages, so since v0.6.0 a `logo_alt` that is left out, or is only that name, leaves the logo without alternative text. Ignored when the host binds its own `BrandResolver`. |
| `unsubscribe_placeholder` | text | `[unsubscribe]` | The address of the footer's unsubscribe link, which the sending service replaces with each recipient's link. |
| `links` | `utm_source` and `utm_medium`, each text | `newsletter`, `email` | The UTM values a campaign's web links carry when its **Campaign tracking** fields are blank; `utm_campaign` falls back to the campaign's slug. Since v0.2.0. |
| `preflight` | array | `subject_max_length` 60, `preheader_max_length` 100, `words_per_image` 50, `image_max_bytes` 1000000, `animated_image_max_bytes` 1000000 | The limits the generic preflight rules warn at, each a positive whole number. The two image limits, since v0.2.0, are the heaviest file in bytes an image picked from the container may be, still or animated. |
| `palette.light`, `palette.dark` | colors by token (`background`, `surface`, `text`, `heading`, `link`, `button`, `button_text`, `divider`), each `#rrggbb` | `[]` | Overrides the compiled email's colors in each mode; a text pair below 4.5:1 contrast is refused. |
| `test_send` | `max_recipients` and `per_hour`, each a positive whole number | `max_recipients` 5, `per_hour` 10 | The most addresses one test send goes to, and the most test sends one user may make in an hour. Since v0.2.0. |
| `list_collection` | a collection handle | `campaign_lists` | The collection whose entries register the sending service's lists, which the add-on ships unless the site has one of that handle; it serves its blueprint. See [Dispatchers](Dispatchers.md). |
| `sending` | `dispatcher` (`sendy`, which sends a one-off through the site's mailer, or `log`), `sendy_merge_fields` (merge tag handle to Sendy field), `sendy_timezone`, `senders` (handle to `name`, `email` and optional `reply_to`), `disk`, `dkim_selectors` (sending domain to its DKIM selectors), `complaint_rate_limit` (percent) | `sendy`, no fields, `America/Chicago`, no senders, `local`, none, `0.3` | The dispatcher a frozen send is handed to, the Sendy field each per-recipient merge tag reads, the timezone a time is given to Sendy in (not used by a campaign's own send time, which is read in `app.timezone` and which Sendy is not given), the approved senders a campaign picks from, the disk approvals and send records are kept on, the DKIM selectors the sender authentication rule looks for, and the complaint rate above which a list blocks a campaign until reviewed; see [Dispatchers](Dispatchers.md) and [Preflight](Preflight.md). A host's own `CampaignDispatcher` binding takes precedence. The environment variables `AETHER_EMAIL_BUILDER_DISPATCHER`, `AETHER_EMAIL_BUILDER_SENDY_TIMEZONE` and `AETHER_EMAIL_BUILDER_SENDING_DISK` set the first, the timezone and the disk. |
| `signup` | `sendy_url`, `sendy_api_key`, `lists` (handle to `id` and `label`), `template`, `confirm_hours`, `link_days`, `honeypot`, `per_minute`, `per_recipient`, `consent_fields` | Sendy unset, no lists, `newsletter`, 48 hours, 365 days, `aeb_website`, 5 a minute, 3 an hour | The signup form, its double opt-in and the subscriber pages; see the README's signup section. The environment variables `AETHER_EMAIL_BUILDER_SENDY_URL` and `AETHER_EMAIL_BUILDER_SENDY_API_KEY` set the Sendy address and key, which sending uses too. Since v0.2.0. |
| `archive` | `enabled` (boolean), `path` (a URL path), `layout` (an Antlers view, or `null`) | on, `email-archive`, `null` | The public page of each sent campaign, at the sending site's address then the path and the campaign's identifier, linked from the email as **View this email in your browser**. One-off sends have pages too. `layout` is the view it is shown inside, which prints `{{ template_content }}` and `{{ archive_head }}`; `null` uses the add-on's own. `enabled` false writes no link and serves no page. |
| `content` | `news` and `people`, each with `collection`, and optionally `category_field`, `category_collection` and `summary_field` | news from `posts` by `post_categories` with `description`, people from `people` | Where the News and People sets read from. A set whose collection does not exist is not offered. A source the host registers with `ContentSources::register()` replaces it, and Events has only a registered one. |
| `template_blueprint_directory` | a directory path, or `null` | `null` | Where the templates' blueprints are written; `null` uses `storage/framework/aether-email-builder/blueprints`. |

The page builder's `aether-page-builder.sets.disabled` list also turns off an email set it names, because the page builder's registry applies it to every instance, including the add-on's own.

The email set handles are `email_heading`, `email_text`, `email_button`, `email_image`, `email_divider`, `email_spacer`, `email_news`, `email_people` and `email_events`.

## The campaign and list collections

The add-on ships the campaign collection (`campaign_collection`, `campaigns` by default), so a site that requires the add-on can author and preview campaigns without creating one (since v0.3.0), and the list collection (`list_collection`, `campaign_lists` by default) the same way (since v0.4.0). Each is titled from its handle in headline case (**Campaigns** and **Campaign Lists** by default), is in every site and has no route; the campaign collection takes its blueprints from the email templates, and the list collection takes the add-on's list blueprint. Each is a definition the add-on supplies, not a file in the site: its entries are saved under `content/collections/<handle>/` like any collection's, and nothing is written for the collection itself until someone saves its settings in the Control Panel, after which the site's own file is used. A site that already has a collection of either handle keeps its own, with its own route and settings; the add-on supplies only the blueprints. To replace a shipped collection, edit and save its settings in the Control Panel, or add `content/collections/<handle>.yaml`; the Control Panel's **Create Collection** refuses the handle because the collection already exists. Deleting a shipped collection deletes its entries, and the shipped collection then returns, empty. Statamic offers live preview only for a collection with a route, so give the campaign collection one in your site to get the live preview targets.

## The Email Content field

The fieldtype `aether_email_content` is a Bard field that offers the registered email sets and no page builder set. A page builder field offers no email set. Its `allowed_sets` option, a list of set handles, narrows it to those sets; a template's blueprint sets it to the template's sets.

## Email templates

The `EmailTemplateRegistry` holds the templates, each with a handle, a label, a layout view, its allowed sets and a preflight profile name. The add-on registers `newsletter`, which allows every email set still on and uses the profile `newsletter`, unless the site registers its own `newsletter`. Each template becomes a blueprint of the campaign collection, with a `title` field and a `Content` field (`email_builder`) offering exactly its sets. A set a template names that is unknown, or turned off by either disabled list, stops the boot with a message naming it. The collection's blueprints come only from the add-on's directory and `resources/blueprints/vendor/collections/<collection>/`, not from `resources/blueprints/collections/<collection>/`.

`php artisan aether-email-builder:templates` prints each template's handle, label, layout view, allowed sets and profile.

On Statamic before 6.45.0, the campaign blueprints load only with the patch `statamic-blueprint-namespace-slash.patch` from `uams-web/patches-statamic-cms` applied.

## Campaign links

Compiling a campaign makes every relative and entry link absolute on the sending site, and adds the campaign's UTM values to every web link, in both the HTML and text parts (since v0.2.0). A campaign's **Campaign tracking** fields set `utm_source`, `utm_medium` and `utm_campaign`; a blank field uses the `links` config, or the campaign's slug for `utm_campaign`. A button's **Campaign tracking** toggle turns them off for that button. Preflight blocks a link with no address, a script address, a relative or malformed address, a per-recipient value, and a link to an unpublished entry, and warns on an `http:` link and on text such as "click here". A message needs exactly one unsubscribe link in each part.

## Merge tags

`MergeTagRegistry` (since v0.2.0) holds the merge tags a campaign may use, each a `MergeTag` with a handle, a description, a sample value and a fallback. The defaults are `first_name` (fallback `there`) and `site_name` (fallback `us`); a host registers more from its provider's `boot()`. A campaign writes a tag as `{{ first_name }}`. Saving a title, subject, preheader or content that uses an unregistered tag fails, naming the tag and the field, as does a tag in a link's address. Compiling writes each registered tag as the placeholder `%%merge:first_name%%`; `MergeTagRegistry::fill()` replaces every placeholder with a recipient's values, escaped in the HTML part, giving the fallback for a missing or empty value, and refuses a placeholder for a tag no longer registered. The preview, its downloads and a test send show the sample values. The unsubscribe link (`unsubscribe_placeholder`) and Sendy's view-in-browser link (`[webversion]`, which the add-on does not write: it links to its own [archive page](https://github.com/UAMS-Web/aether-email-builder#archive)) are the sending service's placeholders and pass through untouched. The archive page points a `[webversion]` link written in a campaign at itself.

## Campaign preview

A campaign entry's actions include **Preview email**, which opens `cp/aether-email-builder/campaigns/{id}/preview`: the saved campaign's preflight result, its subject, and its compiled email in a sandbox frame or its plain-text part. A toolbar of links chooses the view, a desktop or 375-pixel mobile width, and a light or dark color scheme, and downloads the compiled HTML and plain text as files named from the campaign's slug, each stamped as a preview with a banner or notice and a sample unsubscribe address so it cannot be sent as it is (since v0.2.0). Only a user who may view the entry can open it, and the campaign collection needs no route. The page does not show unsaved edits. Where the campaign collection has a route, Statamic's live preview also offers `Email`, `Plain text` and `Preflight` targets beside the entry, which do, at `/!/aether-email-builder/preview/{email,text,preflight}` and answering only a live preview token of a campaign (since v0.2.0); without a route Statamic shows no live preview.

## Signup form and subscriber pages

`{{ campaigns:form lists="news" }}` renders a subscription form for lists on the `signup.lists` allow-list (since v0.2.0). A submission mails a confirmation email compiled in the sending site's brand and sends nothing to Sendy; the address exists only, encrypted, inside the signed confirmation link. Confirming on that link's page subscribes the address in Sendy with its consent record. The public pages are under `/!/aether-email-builder/`: `signup/confirm`, `signup/cancel`, `preferences` and `unsubscribe`, each reached by a signed, expiring link; `POST unsubscribe` is the one-click unsubscribe target and needs no form token.

## Example

```php
// config/aether-email-builder.php
return [
    'email_blocks' => [
        'disabled' => ['email_spacer'],
    ],
    'templates' => [
        'memo' => ['label' => 'Memo', 'layout' => 'emails.layouts.memo', 'sets' => ['email_heading', 'email_text']],
    ],
];
```
