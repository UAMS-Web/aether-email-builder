# Email templates

A template decides what a campaign may contain and how it is laid out; the compiler turns its blocks into email-safe HTML. This page covers the template registry, adding or replacing a template, and what the compiled output carries.

## Templates and the registry

A template names what a campaign may contain and how it is laid out: a handle, a label, a layout view, the email sets it allows, and a preflight profile name. The add-on ships one, `newsletter`, which allows every email set. Its layout view is `aether-email-builder::email.layouts.newsletter`.

Each template is served as a blueprint of the campaign collection, `campaigns` by default (`campaign_collection` in the config), so a new campaign starts by picking its template, and its **Content** field (`email_builder`) offers exactly the template's sets. The add-on ships the collection itself (see [Reference](Reference.md#the-campaign-and-list-collections)), and a site with its own collection of that handle keeps it. The add-on supplies the blueprints too, which it writes to `storage/framework/aether-email-builder/blueprints` (`template_blueprint_directory`) and rewrites from the registry whenever they differ. Each file it writes starts with a marker line, and it removes only marked files whose template is gone. Because the add-on serves the collection's blueprints from that directory, Statamic no longer reads `resources/blueprints/collections/campaigns/`; a site that overrides a template's blueprint places it in `resources/blueprints/vendor/collections/campaigns/`, which then bypasses the template's set list.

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

A button's address must be an absolute `http`, `https` or `mailto` address, and an image's an `http` or `https` one; any other is refused, so a `javascript:` link cannot reach the output. The compiled email reports its size in bytes, and whether it is near the 102 KB at which Gmail clips a message, which [preflight](Preflight.md) warns about since v0.6.0. An image must have alternative text, both when a campaign is saved and when it is compiled, unless it is marked decorative.

The palette has a light and a dark value for each token. A site overrides any of them in the config; a palette in which text, a heading or a link on the surface, or button text on the button, falls below a 4.5:1 contrast in either mode is refused:

```php
// config/aether-email-builder.php
'palette' => [
    'light' => ['link' => '#0b5394', 'button' => '#0b5394'],
    'dark' => [],
],
```

## Reference

- [Reference](Reference.md): the `templates`, `campaign_collection`, `template_blueprint_directory` and `palette` settings.
- [Email sets](Email-sets.md): the sets a template can allow.
- [Troubleshooting](Troubleshooting.md): a boot or save that stops naming a set, and `Undefined array key 0`.
