<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Add-on configuration
|--------------------------------------------------------------------------
|
| Statamic merges this file into the application's config under the add-on's
| handle (the package name without its vendor: `aether-email-builder`), so
| `config('aether-email-builder.some_key')` reads it. The host publishes it
| to its own `config/` directory with:
|
|     php artisan vendor:publish --tag=aether-email-builder-config
|
| Rename this file to `config/<handle>.php` when the package is renamed. Delete
| it, and the config test in `tests/Integration/ServiceProviderTest.php`, if the
| add-on has no settings.
|
| Give every setting a comment saying what it does and which values it takes,
| and a default that is safe to leave unset.
|
*/

return [

    'email_blocks' => [

        // Email set handles to turn off, such as 'email_spacer'. A handle listed here is
        // never registered, so the email content field does not offer it. This mirrors the
        // page builder's `blocks.disabled` and `sets.disabled` lists for the email sets.
        'disabled' => [],

        // The handle of the asset container the image set picks from, or null for an image URL
        // field. Name one on a host with more than one container: Statamic cannot choose for an
        // asset field that names none. A still image is resized through Glide; a GIF is sent from the container's public URL.
        'image_container' => null,

    ],

    // The handle of the collection whose entries are campaigns. Each registered template is
    // served as one of its blueprints, so the collection's blueprint picker is the template
    // picker. The add-on ships this collection; a site that has its own collection of the
    // same handle uses that one instead, with the add-on's blueprints.
    'campaign_collection' => 'campaigns',

    // The handle of the collection whose entries register the sending service's lists: the
    // list's ID in Sendy and its metadata, never its members. The add-on ships this
    // collection in every site, so each site can hold its own lists; a site that has its own
    // collection of the same handle uses that one instead, with the add-on's blueprint.
    'list_collection' => 'campaign_lists',

    // Templates your site adds beside the add-on's own, by handle, such as:
    //
    //     'event' => [
    //         'label' => 'Event invitation',
    //         'layout' => 'emails.layouts.event',
    //         'sets' => ['email_heading', 'email_text', 'email_button'],
    //         'profile' => 'default',
    //     ],
    //
    // `sets` lists the email set handles the template's blueprint offers; each must be an
    // email set the field offers. `profile` names the preflight profile and defaults to
    // 'default'. A provider can register the same through EmailTemplateRegistry::register().
    'templates' => [],

    // The directory the templates' blueprints are written to, which is served as the campaign
    // collection's blueprints. Null uses storage/framework/aether-email-builder/blueprints.
    'template_blueprint_directory' => null,

    // The colors compiled emails use, as overrides of the add-on's palette by token, each a
    // #rrggbb value: background, surface, text, heading, link, button, button_text and divider.
    // Every text pair (text, heading and link on surface, button_text on button) must keep a
    // contrast of at least 4.5:1 in both modes, or the palette is refused.
    'palette' => [
        'light' => [],
        'dark' => [],
    ],

    // The sending site's identity in a campaign's header and footer. `default` applies to every
    // site and `sites.<handle>` overrides it; the site's name comes from the site itself. Values:
    // `logo_url` and `parent_logo_url` (absolute http or https addresses; https avoids clients blocking them), `logo_alt`, `parent_name`,
    // `postal_address` (text with line breaks, or a list of lines), and `notices`, lists of footer
    // paragraphs keyed by template profile. A host that keeps these elsewhere binds its own
    // `UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver` instead.
    'brand' => [
        'default' => [],
        'sites' => [],
    ],

    // The text the sending service replaces with each recipient's unsubscribe link, written as the
    // footer's unsubscribe address. `[unsubscribe]` is the placeholder Sendy uses.
    'unsubscribe_placeholder' => '[unsubscribe]',

    // The UTM values every web link in a campaign carries when the campaign leaves its own blank:
    // `utm_source` and `utm_medium`, each a word. The campaign value, `utm_campaign`, defaults to
    // the campaign's slug. A link that already sets a UTM parameter keeps its own value, and a
    // button can turn tracking off. No per-recipient value is ever added.
    'links' => [
        'utm_source' => 'newsletter',
        'utm_medium' => 'email',
    ],

    // The public archive: a page for each sent campaign, one-off sends to pasted addresses
    // included, at `<site address>/<path>/<campaign id>`, which the email links to as
    // "View this email in your browser". `layout` is the view the page is shown inside, such as your site's
    // `layout`; print `{{ archive_head }}` in its head for the canonical and OpenGraph tags.
    // Null uses the add-on's own plain layout. Set `enabled` to false to publish nothing.
    'archive' => [
        'enabled' => true,
        'path' => 'email-archive',
        'layout' => null,
    ],

    // Where the News and People email sets read from. Each lists the entries picked, or else the
    // newest of the sending site: `category_field` holds an entry's categories, which are entries of
    // `category_collection`, and `summary_field` is shown under each title. A set whose collection
    // does not exist is not offered. A host replaces any source, and gives Events one, with
    // `ContentSources::register()` from its provider's `boot()`.
    'content' => [
        'news' => [
            'collection' => 'posts',
            'category_field' => 'post_categories',
            'category_collection' => 'post_categories',
            'summary_field' => 'description',
        ],
        'people' => [
            'collection' => 'people',
        ],
    ],

    // The limits the add-on's generic preflight rules warn at, each a positive whole number:
    // `subject_max_length` and `preheader_max_length` in characters; `words_per_image`, the
    // fewest words of text each image should have beside it; and `image_max_bytes` and
    // `animated_image_max_bytes`, the heaviest file an image picked from the container may be,
    // still or animated, in bytes. Leave a key out to keep its default.
    // The host adds its own rules, such as its brand and compliance rules, as a pack: see the
    // README's "Preflight" section.
    'preflight' => [
        'subject_max_length' => 60,
        'preheader_max_length' => 100,
        'words_per_image' => 50,
        'image_max_bytes' => 1_000_000,
        'animated_image_max_bytes' => 1_000_000,
    ],

    // The test send: `max_recipients`, the most addresses one test may go to, and `per_hour`, the
    // most tests one user may send in an hour. Each is a positive whole number. A test goes
    // through the host's configured mailer to the typed addresses only, never to a list.
    'test_send' => [
        'max_recipients' => 5,
        'per_hour' => 10,
    ],

    // The public signup form (`{{ campaigns:form }}`), its double opt-in, the preference center
    // and the unsubscribe landings. The add-on never stores a subscriber's address: until the
    // confirmation link is followed, the address exists only, encrypted, inside that link.
    'signup' => [

        // The Sendy installation's base address, such as https://sendy.example.org, and its API
        // key (Sendy's Settings page). No signup is taken until both are set.
        'sendy_url' => env('AETHER_EMAIL_BUILDER_SENDY_URL'),
        'sendy_api_key' => env('AETHER_EMAIL_BUILDER_SENDY_API_KEY'),

        // The lists a form may subscribe to, by a handle of your choosing, such as:
        //
        //     'news' => ['id' => 'the list ID Sendy shows under View all lists', 'label' => 'Monthly news'],
        //
        // A form names lists by handle; a handle not listed here is refused. The preference
        // center offers every list here.
        'lists' => [],

        // The email template the confirmation email is compiled with, by handle.
        'template' => 'newsletter',

        // How long a confirmation link works, in hours, and a preference-center or unsubscribe
        // link, in days. Each is a positive whole number.
        'confirm_hours' => 48,
        'link_days' => 365,

        // The name of the form's hidden honeypot field. A submission that fills it in is
        // answered as if it succeeded, and nothing is sent.
        'honeypot' => 'aeb_website',

        // The most submissions one IP address may make in a minute, and the most valid signup
        // attempts for one address in an hour, whatever the IP address. A signup over the
        // address's limit is answered as sent, and sends nothing.
        'per_minute' => 5,
        'per_recipient' => 3,

        // The Sendy custom fields the consent record is written to, by part. Each must exist
        // on the list in Sendy, named by its personalization tag; set a part to null to leave
        // it out. The source address and the IP address go in Sendy's own `referrer` and
        // `ipaddress` fields.
        'consent_fields' => [
            'submitted_at' => 'SignupSubmittedAt',
            'confirmed_at' => 'SignupConfirmedAt',
            'site' => 'SignupSite',
            'lists' => 'SignupLists',
        ],

    ],

    // Sending a campaign to its lists, once it has passed preflight and been approved. The
    // Sendy installation is the one `signup` names.
    'sending' => [

        // The dispatcher that hands a frozen send to the sending service: `sendy`, or `log`,
        // which writes each send to the log and sends nothing. With `sendy`, a one-off send to
        // pasted addresses goes through the site's own mailer instead, after each address is
        // checked against every list of the campaign's site. A host may bind its own
        // `CampaignDispatcher` instead, which takes precedence over this.
        'dispatcher' => env('AETHER_EMAIL_BUILDER_DISPATCHER', 'sendy'),

        // The Sendy field each per-recipient merge tag reads, by tag handle, named by its
        // personalization tag, such as `'first_name' => 'FirstName'`. Each must exist on the
        // lists in Sendy. A tag not listed here is the same for every recipient, so it is filled
        // once when the send is frozen, or gets its fallback.
        'sendy_merge_fields' => [],

        // The timezone a send's time is given to Sendy in, when it is handed over before that time.
        // The add-on holds a scheduled campaign until it is due and gives Sendy no time, so this
        // does not change when a campaign goes out: that is read in `app.timezone`.
        'sendy_timezone' => env('AETHER_EMAIL_BUILDER_SENDY_TIMEZONE', 'America/Chicago'),

        // The approved senders a campaign is sent from, by a handle of your choosing, such as:
        //
        //     'news' => ['name' => 'UAMS News', 'email' => 'news@example.org', 'reply_to' => 'news@example.org'],
        //
        // A campaign picks one by handle; no free-form from address is offered.
        'senders' => [],

        // The DKIM selectors each sending domain signs with, which the sender authentication
        // preflight rule checks for a key, such as ['example.org' => ['s1', 's2']]. A sender's
        // domain with no selector here cannot pass the rule.
        'dkim_selectors' => [],

        // The highest complaint rate, in percent, a list's last send may have had before a
        // campaign to it is blocked pending review.
        'complaint_rate_limit' => 0.3,

        // The filesystem disk that keeps each campaign's approval and each frozen send: the
        // compiled message, the list IDs and the sender. A list send holds no recipient address. A
        // one-off's pasted addresses are kept here until a send hands them to a dispatcher or someone
        // removes them; its send record then holds only their count and hash. The hash of each address that opted out of one-off sends is kept here too.
        'disk' => env('AETHER_EMAIL_BUILDER_SENDING_DISK', 'local'),

    ],

];
