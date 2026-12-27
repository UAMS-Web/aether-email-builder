One entry per symptom: the message or behavior, its cause, and the fix.

- [`Undefined array key 0` when opening the campaigns collection](#undefined-array-key-0-when-opening-the-campaigns-collection)
- [The site stops at boot naming an email set](#the-site-stops-at-boot-naming-an-email-set)
- [A campaign will not save, naming a set](#a-campaign-will-not-save-naming-a-set)
- [Fixed](#fixed)

## `Undefined array key 0` when opening the campaigns collection

The campaigns collection, or a new campaign, fails to load, and the log holds:

```text
local.ERROR: Undefined array key 0
```

**Cause:** the add-on serves the campaign blueprints from a blueprint namespace, and Statamic's namespace lookup fails this way before 6.45.0 (statamic/cms#15880, fixed by statamic/cms#15881).

**Fix:** update `statamic/cms` to 6.45.0 or later, or apply `statamic-blueprint-namespace-slash.patch` from [`uams-web/patches-statamic-cms`](https://github.com/UAMS-Web/patches-statamic-cms).

## The site stops at boot naming an email set

Every page fails with a message like this one:

```text
The email template 'event' names the set 'email_quote', which is not an email set the field offers: it is unknown, or turned off by `aether-email-builder.email_blocks.disabled` or `aether-page-builder.sets.disabled`.
```

**Cause:** a template in the `templates` config, or one registered from a provider, names a set the Email Content field does not offer. The set is either misspelled or turned off in `email_blocks.disabled` or the page builder's `aether-page-builder.sets.disabled` list.

**Fix:** correct the set handle, or remove it from the template, or turn the set back on. The handles are `email_heading`, `email_text`, `email_button`, `email_image`, `email_divider` and `email_spacer`.

## A campaign will not save, naming a set

Saving a campaign fails with a message like `The set 'email_image' is not one this template allows.`

**Cause:** the content holds a set its template does not allow, for example after a set was removed from the template.

**Fix:** remove that block from the campaign, or add the set back to the template.

## Fixed

Problems fixed in a release stay here, with the release that fixed them, instead of being deleted.

### A scheduled campaign goes out at the wrong hour

Fixed in v0.6.0. On a site whose `app.timezone` is not `UTC`, the send time was read as UTC, so with `America/Chicago` a campaign set for 9:00 AM went out at 3:00 AM or 4:00 AM. The time is now the one the **Send at** field shows. After the update, a campaign that is approved and has a send time needs approving again, and a send that is already waiting keeps the wrong hour: cancel it and send it again.
