# Aether Email Builder

A Statamic add-on (`uams-web/aether-email-builder`) for building email campaigns: email-safe HTML assembled from page builder blocks, with preflight checks, preview and test sends.

## Status

The repository holds the skeleton it was started from and no features yet. The features are tracked in [the issues](https://github.com/UAMS-Web/aether-email-builder/issues), and this README describes each one once it exists.

## Requirements

PHP 8.4 or later and Statamic 6.43.2 or later, matching `composer.json`. `tests/Unit/ReadmeTest.php` fails when these drift from it.

## Installation

```bash
composer require uams-web/aether-email-builder
```

The service provider is discovered through `extra.laravel.providers`. To change the add-on's settings, publish its config file:

```bash
php artisan vendor:publish --tag=aether-email-builder-config
```

## License

No license is declared yet. The choice waits on the general decision from UAMS legal in [`UAMS-Web/uams-statamic#261`](https://github.com/UAMS-Web/uams-statamic/issues/261).

## Development

Developing against a host application is covered in [the development guide](docs/DEVELOPMENT.md), and the Packagist and Marketplace steps in [the submission checklist](docs/SUBMISSION.md). `composer ci` runs the whole gate.

## Namespace

The add-on owns the `UAMSWeb\Aether\EmailBuilder` prefix, mapped to `src/`.
