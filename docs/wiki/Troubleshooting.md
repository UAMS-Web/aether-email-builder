One entry per symptom: the message or behavior, its cause, and the fix.

- [`Undefined array key 0` when opening the campaigns collection](#undefined-array-key-0-when-opening-the-campaigns-collection)
- [The site stops at boot naming an email set](#the-site-stops-at-boot-naming-an-email-set)
- [A campaign will not save, naming a set](#a-campaign-will-not-save-naming-a-set)
- [A sent or scheduled campaign never goes out](#a-sent-or-scheduled-campaign-never-goes-out)
- [A large one-off send ends `uncertain` partway through](#a-large-one-off-send-ends-uncertain-partway-through)
- [Every approved campaign needs approving again after an update](#every-approved-campaign-needs-approving-again-after-an-update)
- [Preflight blocks the sender's domain](#preflight-blocks-the-senders-domain)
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

**Fix:** correct the set handle, or remove it from the template, or turn the set back on. The handles are `email_heading`, `email_text`, `email_button`, `email_image`, `email_divider`, `email_spacer`, `email_news`, `email_people` and `email_events`.

## A campaign will not save, naming a set

Saving a campaign fails with a message like `The set 'email_image' is not one this template allows.`

**Cause:** the content holds a set its template does not allow, for example after a set was removed from the template.

**Fix:** remove that block from the campaign, or add the set back to the template.

## A sent or scheduled campaign never goes out

**Send campaign** reports `Campaign queued to send as send`, with the send's ID, and nothing arrives.

**Cause:** the send waits in the site's queue and no queue worker is running, or the check made when it was due stopped it. A stopped send's record says `blocked`, and the log holds `A campaign send was not dispatched: preflight blocked it when it was due.` with the rules. The sending service can also have refused the send, or not confirmed it: the log then holds `A campaign send failed.` with the service's answer and `uncertain`, which is true when the campaign may have gone out.

**Fix:** start a queue worker. For a stopped send, fix what the rules name, or what the service refused, then approve and send the campaign again. When `uncertain` is true, look in the sending service first, so nobody gets the campaign twice. See [Dispatchers](Dispatchers.md#scheduled-sends).

## A large one-off send ends `uncertain` partway through

A one-off send to a few hundred recipients ends with the record saying `uncertain`, some recipients have the email and some do not, and the pasted addresses are gone from the record.

**Cause:** the mailer sends every message in one loop inside the queued job, which sets no time limit of its own. Laravel's queue worker stops a job after 60 seconds by default (where `pcntl` is present), so the worker stopped the send partway. The record does not say how many messages went, and the pasted addresses are removed once a one-off has an outcome. A synchronous (`sync`) queue meets the web request's own time limit instead. Past `retry_after` (90 seconds by default) a second worker can also take the job for dead. It sends nothing, but it marks the send `uncertain` and removes the pasted addresses while the first worker is still sending. If the first worker finishes, the record then says `sent`.

**Fix:** give the worker a time limit long enough for the largest one-off (recipients multiplied by the seconds one message takes, plus a margin; for 500 recipients at about half a second a message, `php artisan queue:work --timeout=300`), and set `retry_after` on the queue connection in `config/queue.php` to more than that limit, such as 360. `retry_after` must be the longer of the two. Before sending this campaign again, check the mail server's log for who already received it, and paste the addresses again. See [Dispatchers](Dispatchers.md#scheduled-sends).

## Every approved campaign needs approving again after an update

**Cause:** an approval covers the compiled email. An update that changes the HTML of every email, as v0.6.0 does, voids each approval that has not been used for a send yet.

**Fix:** approve those campaigns again. A send that is already waiting is not affected: it goes out as it was approved.

## Preflight blocks the sender's domain

Preflight lists `generic.sender_authentication`, for example `No DKIM selector is configured for example.org, so its DKIM key cannot be checked.`

**Cause:** the sender's domain is missing an SPF, DKIM or DMARC record, publishes more than one SPF or DMARC record, has no entry in `sending.dkim_selectors`, or could not be looked up.

**Fix:** add the selector the sending service signs with to `sending.dkim_selectors`, or have the domain's DNS corrected, then check again after about ten minutes at most, since answers are kept that long.

## Fixed

Problems fixed in a release stay here, with the release that fixed them, instead of being deleted.

### A scheduled campaign goes out at the wrong hour

Fixed in v0.6.0. On a site whose `app.timezone` is not `UTC`, the send time was read as UTC, so with `America/Chicago` a campaign set for 9:00 AM went out at 3:00 AM or 4:00 AM. The time is now the one the **Send at** field shows. After the update, a campaign that is approved and has a send time needs approving again, and a send that is already waiting keeps the wrong hour: cancel it and send it again.

### Nobody hears that a campaign was not sent

Fixed in v0.6.0. When a campaign sent at once was stopped, refused by the sending service, or could not be confirmed, only the send record and the log said so. The person who ran **Send campaign** now gets an email, as the person who schedules a send does. See [Dispatchers](Dispatchers.md#scheduled-sends).

### A rejected campaign goes out at its send time

Fixed in v0.6.0. Rejecting a campaign left a send that was already waiting in place. It now cancels that send, and a send that comes due after a rejection is stopped.
