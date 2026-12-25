# Development loop against a host

The gate (`composer ci`) boots a minimal Statamic through Testbench. Behavior that depends on a real install (the add-on discovered through Composer, its Control Panel assets published, its routes served) needs a real Statamic host. This page is the loop for exercising the add-on in one, and the setup the `host-only-behavior-needs-a-host-run` rule and the `host-app-tests` skill assume once the add-on is onboarded to the sync.

## The gate

On a fresh clone, `composer install` and then `npm ci` (in that order, since `@statamic/cms` links into `vendor/`) set the checkout up. `composer ci` is the gate, and it stops at the first failure:

| Step | Script | What it checks |
| --- | --- | --- |
| Repository guards | `composer test:scripts` | the checks under `scripts/` and the synced skills' scripts |
| `@pest-mutate-ignore` markers | `composer test:mutate-ignore` | each marker is shaped so Pest reads it |
| Parallel safety | `composer test:parallel-safe` | no test shares a fixed file, cache key or storage directory with another |
| Formatting | `composer test:pint` | Pint, in check mode |
| Refactors | `composer test:refactor` | Rector, as a dry run |
| Static analysis | `composer stan` | Larastan |
| Tests | `composer test` | Pest's `Unit` and `Integration` suites, in parallel workers |

`composer test:serial` runs the same suites in one process, which is the first thing to try when a failure looks order-dependent. GitHub Actions runs the same scripts as separate jobs in `.github/workflows/ci.yml`. `npm run build` rebuilds the Control Panel assets into `resources/dist`, which is committed.

## Golden files

`tests/Fixtures/email/` holds compiled emails, byte for byte, that the compiler's tests compare against: `CampaignCompilerTest` for a whole campaign's HTML and text parts, and `EmailCompilerTest` for single blocks and the wrapper. A change to a template, a partial or the compiler that changes the output fails them, naming the file. After an intended change, write the files afresh and read the difference before committing it:

```bash
AEB_WRITE_GOLDEN=1 vendor/bin/pest tests/Integration/CampaignCompilerTest.php
AEB_WRITE_GOLDEN=1 vendor/bin/pest tests/Integration/EmailCompilerTest.php
git diff -- tests/Fixtures/email
```

A changed golden file also changes its browser screenshots, which are refreshed as [below](#browser-screenshots-of-the-compiled-emails) says.

## The host

Keep one persistent Statamic 6 host per developer machine, in the directory the local web server serves (Herd's, on the maintainers' machines), named for the add-on it serves:

```
aether-email-builder-host
```

It is a stock `statamic/statamic` project with one change: `composer.json` carries a path repository pointing at the add-on checkout, and requires the add-on at `@dev`. Record any other change the add-on needs (for example, turning on multisite and defining two sites, if the add-on is about sites) in the host's own files, so it can be rebuilt from this page, and add that step to the list below.

## Rebuilding the host

Run these in the web server's directory. `<path-to-addon-checkout>` is the absolute path of the primary checkout or the slot being tested; it differs per machine, so it is written as a placeholder here.

```bash
composer create-project statamic/statamic aether-email-builder-host
cd aether-email-builder-host
composer config repositories.addon path "<path-to-addon-checkout>"
composer config minimum-stability dev
composer config prefer-stable true
composer require uams-web/aether-email-builder:@dev
```

## Picking up a change

A path repository installs by symlink where the filesystem allows it, so an edit in the checkout is live in the host with no further step. Where a symlink cannot be created Composer copies instead, and a change then needs `composer reinstall uams-web/aether-email-builder`. Check which one happened: `vendor/uams-web/aether-email-builder` is a symlink to the checkout, or it is not.

To run the host against a worktree slot rather than the primary checkout, repoint that symlink and set it back afterwards. In PowerShell, from the host root, with the slot's absolute path in place of `<slot-path>`:

```powershell
$link = 'vendor\uams-web\aether-email-builder'
[System.IO.Directory]::Delete($link, $false)                  # removes the link, not its target
New-Item -ItemType SymbolicLink -Path $link -Target '<slot-path>'
```

On macOS or Linux, `ln -sfn <slot-path> vendor/uams-web/aether-email-builder` does the same.

The add-on's namespace takes the shape `UAMSWeb\Aether\<Product>` (or `UAMSWeb\Aether\<Family>\<Product>`), and a package maps only its own full prefix; the add-on's own prefix is in [the README](../README.md#namespace). The autoloader maps the add-on's namespace to that path, so a class added on the slot's branch loads with no `composer dump-autoload`. A change to `composer.json` (a new provider, a new `extra.statamic` key) needs `composer update uams-web/aether-email-builder` from the host root, and the `Discovered Addon:` line at the end of the output confirms discovery.

## Confirming the add-on loaded

From the host root:

```bash
php artisan package:discover                      # lists uams-web/aether-email-builder
php artisan tinker --execute='echo \Statamic\Facades\Addon::all()->map->package()->implode(",");'
```

Then request `/cp/addons` as a super user, in a browser or in process, and confirm the page lists the add-on with the version of the checked-out branch.

## Control Panel assets

`npm run build` writes the production build to `resources/dist`, which is committed. In the host, `php artisan vendor:publish --tag=aether-email-builder --force` copies `resources/dist/build` to `public/vendor/aether-email-builder/build`, and `statamic:install` does the same after a `composer update`. After publishing, the `/cp/addons` page references the built `cp-<hash>.js` and `cp-<hash>.css` under `/vendor/aether-email-builder/build/assets/`. `npm ci` needs `vendor/statamic/cms`, because `@statamic/cms` is a `file:` link into it, so run `composer install` first.

## Editions can be added later

An add-on declares no editions by default. Whether it can gain `["free", "pro"]` after a public tag without disturbing installs was measured in a host by pointing the path repository at a copy of an add-on without editions and then at one with `extra.statamic.editions` set to `["free", "pro"]`, each followed by `composer update` and a read of `Addon::get('<package>')`.

| State | `editions()` | `edition()` |
| --- | --- | --- |
| No editions declared | empty | `null` |
| `["free", "pro"]` declared, nothing configured in the host | `["free", "pro"]` | `"free"` |
| `["free", "pro"]` declared, host config names `pro` | `["free", "pro"]` | `"pro"` |
| No editions declared, host config names `pro` | empty | throws `Invalid edition [pro]` |

So declaring editions later, with `free` first, leaves an install that never chose an edition on `free`: adding them is not breaking. The one failure is the host that names an edition for an add-on that declares none, which only a deliberate `config/statamic/editions.php` entry produces. `Addon::edition()` returns the configured edition, else the first declared one, which is why `free` must stay first. Measured on Windows 11 with `statamic/cms` v6.35.1 and PHP 8.4.20, for `statamic-multisite-forms`. macOS is not yet measured. The Marketplace side (whether the product's edition list must match at the first public tag) was not measured.

## Running the host-bound tests

`tests/Feature/` holds tests that extend the host's `Tests\TestCase`. They are not part of `composer ci`: the package has no `Feature` suite and PHPStan excludes the directory, because `Tests\TestCase` does not exist in this package. From the host root:

```bash
php artisan test vendor/uams-web/aether-email-builder/tests/Feature/HostRegistersAddonTest.php
```

`HostRegistersAddonTest` asserts that the host lists the add-on and registers its service provider. Add a host-bound test for each behavior only a host exercises, and run the whole directory with `php artisan test vendor/uams-web/aether-email-builder/tests/Feature/`. The `host-only-behavior-needs-a-host-run` rule says when a run is required, and the `host-app-tests` skill covers claiming a slot and reading results.

## Patch leakage

The add-on's dev patches for `pestphp/pest-plugin-mutate` must not touch the host, so they are declared in a root-only `patches.json`, never in `extra.patches`. Composer copies a package's `extra` block into the host's `composer.lock`, and `cweagans/composer-patches` reads `extra.patches` back out of it for every package the host requires, so a host running that plugin alongside `pest-plugin-mutate` would try to apply them. The plugin has no such path for a dependency's `patches.json`, and the file is left out of the dist archive.

## Browser screenshots of the compiled emails

`npm run test:browser` screenshots each golden compiled email under `tests/Fixtures/email/` in Chromium, at 375 and 700 pixels wide, in light and in dark mode (`prefers-color-scheme`), and compares each with its baseline in `tests/Browser/screenshots/` (`tests/Browser/emails.spec.js`). Every request is refused, so remote images show as a client that blocks images shows them. The chain's `browser-tests` job runs it in CI on `ubuntu-latest`.

**The baselines are made on that Linux runner only.** A screenshot depends on the platform's fonts and rendering, so each baseline's file name ends in `-linux`, and a run on Windows or macOS finds no baseline rather than a false difference: it fails, and writes its own `-win32` or `-darwin` images beside the baselines, which `.gitignore` keeps out of commits. Any changed pixel fails the check (`maxDiffPixels: 0`, `threshold: 0`). To refresh them after an intended change to a template or the compiler, once the golden files are updated:

1. Push the branch.
2. Run the **Browser baselines** workflow on it (Actions tab, or `gh workflow run browser-baselines.yml --ref <branch>`), or add the `browser-baselines` label to its pull request. The label runs it once each time it is added, so remove it and add it again for another refresh.
3. Replace the baselines with its `browser-baselines` artifact, which holds the whole set written afresh: `rm -rf tests/Browser/screenshots && gh run download <run-id> -n browser-baselines -D tests/Browser/screenshots`. Check each changed image shows the change you meant, and commit the folder.

A change of the runner image, or of Chromium through a Playwright update, can change every screenshot; refresh the same way, and say in the pull request why the images changed.

**What the screenshots cannot see.** They are Chromium's rendering, not a mail client's:

- Outlook for Windows draws with Word's engine: the `<!--[if mso]>` ghost tables and the button markup it reads are never drawn here.
- Gmail rewrites and strips CSS, ignores some `<style>` rules and media queries, and clips a long message; none of that happens here.
- Forced dark mode: Outlook.com and the Gmail apps invert or rewrite colors themselves rather than reading the `prefers-color-scheme` palette, and Apple Mail has its own handling. Only the add-on's own dark palette is shown.
- Images are always blocked here, so an image's own rendering, and a client that shows images, are not checked.

Those are checked in real clients at release (below), as `docs/DECISIONS.md` records.

## Checking a release in real mail clients

The release owner follows this before tagging a release, so each release records how its email looked in the clients the screenshots cannot see. It uses the **Send test email** action ([README](../README.md#test-send)).

### Does this release need it?

Only a change to what a recipient receives needs a new check. List what changed in the compiled output since the last release:

```bash
git fetch --tags origin
git diff --stat "$(git describe --tags --abbrev=0 origin/main)" origin/main -- resources/views/email resources/fieldsets src/Compiler config/aether-email-builder.php
```

When it prints nothing, no part of a compiled email changed. Record that on the release's check issue (below) with the command and its empty output, and stop. Otherwise run every step.

### What you need

- **A host that delivers mail.** A Statamic host with the release installed, whose `MAIL_MAILER` reaches the internet (SMTP or SES). The `log` and `array` mailers deliver nothing.
- **A fixture campaign.** In the host's campaign collection, a `newsletter` campaign named `Client check` that holds:
  - every email set, and a two-column row;
  - a linked rich-text paragraph and a list;
  - a button;
  - an image with alternative text, at a public `https` address.

  Keep it on the host between releases, and add any set a release introduces.
- **Three fixture inboxes**, each an account the release owner controls and keeps for this check alone:

  | Inbox | Clients checked in it |
  | --- | --- |
  | A Microsoft account | Outlook for Windows (classic, which draws with Word), and Outlook.com in a browser |
  | A Google account | Gmail in a browser, and the Gmail app on a phone |
  | An Apple iCloud account | Apple Mail on macOS, and Mail on iOS |

  Their addresses are not written in this repository, which is public. The release owner keeps them.

### Send

1. Open `Client check` in the host's Control Panel and run **Send test email** with the three fixture addresses. One send reaches all three; the action allows five addresses and ten sends an hour.
2. Confirm the Control Panel reports the send. A refusal names the reason: fix it and send again.

### Check each client

In each of the six clients, open the message, allow images, and take one screenshot of the whole message. Where the client has a dark mode (Outlook.com, both Gmail clients, both Apple clients), take a second screenshot in dark mode.

In each screenshot, look for:

- the inbox list showing the preheader after the subject;
- the 600px column centered, and the two-column row side by side on a desktop, stacked on a phone;
- the button drawn with its color and label, not as a bare link;
- the image shown, at its size, with nothing stretched;
- the header lockup, and the footer with its postal address and the sample unsubscribe link;
- every text legible on its background, in both modes;
- in Gmail, no `[Message clipped]` link at the end.

### Record

Open an issue titled ``Check `vX.Y.Z` in real mail clients``, with a row per client:

| Client | Checked | Light | Dark | Defects |
| --- | --- | --- | --- | --- |
| Outlook for Windows (classic) | yes / no, and why | screenshot | none | ... |

Attach the screenshots to the issue. A client not checked stays in the table with the reason (no access to the device, for example), so a gap is visible. File each defect as its own bug issue and link it from the row. Close the check issue when the table is complete, then tag the release.

### When to buy a rendering service

`docs/DECISIONS.md` (#13) records the trigger: the first rendering defect found in Outlook for Windows or Gmail, the clients the screenshots cannot see. When a check finds one, file it with the `research` label as well as the bug, and reopen the choice of a paid rendering service on it. Prices were last recorded on 2026-12-24, in the #13 entry.

## Platforms

The procedure above was measured on Windows 11 with PHP 8.4 for `statamic-multisite-forms`. The host would be created the same way under Herd on a Mac; whether the path repository symlinks there is expected but not measured. Record what you measure on each platform here.
