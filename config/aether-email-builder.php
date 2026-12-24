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

    ],

];
