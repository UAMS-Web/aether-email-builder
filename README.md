# Aether Email Builder

A Statamic add-on (`uams-web/aether-email-builder`) for building email campaigns: email-safe HTML assembled from page builder blocks, with preflight checks, preview and test sends.

## Status

The add-on registers its starting email sets and the field that offers them. It compiles, previews and sends nothing yet. The features are tracked in [the issues](https://github.com/UAMS-Web/aether-email-builder/issues), and this README describes each one once it exists.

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

Each set's fields are the fieldset `aether-email-builder::<handle>`, and each renders through the view `aether-email-builder::email.sets.<handle>`, which is a placeholder for now. A host overrides a view by placing its own copy at `resources/views/vendor/aether-email-builder/email/sets/<handle>.antlers.html`.

The image set takes the address of a hosted image and its alternative text; it does not pick from an asset container yet.

To turn a set off, list its handle in the published config. A handle listed in the page builder's `aether-page-builder.sets.disabled` list is turned off here too, because the registry applies that list to every instance:

```php
// config/aether-email-builder.php
'email_blocks' => [
    'disabled' => ['email_spacer'],
],
```

## License

No license is declared yet. The choice waits on the general decision from UAMS legal in [`UAMS-Web/uams-statamic#261`](https://github.com/UAMS-Web/uams-statamic/issues/261).

## Development

Developing against a host application is covered in [the development guide](docs/DEVELOPMENT.md), and the Packagist and Marketplace steps in [the submission checklist](docs/SUBMISSION.md). `composer ci` runs the whole gate.

## Namespace

The add-on owns the `UAMSWeb\Aether\EmailBuilder` prefix, mapped to `src/`.
