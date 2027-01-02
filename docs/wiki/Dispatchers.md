A dispatcher hands a checked, compiled campaign to a sending service. This page is the contract every dispatcher keeps, so a host or a later release can add a service without changing the add-on, and the order in which the add-on's gate runs before any dispatcher is called.

The contract was decided on [#14](https://github.com/UAMS-Web/aether-email-builder/issues/14). The add-on ships two dispatchers: the Sendy dispatcher ([#18](https://github.com/UAMS-Web/aether-email-builder/issues/18)) and the Laravel mailer dispatcher ([#21](https://github.com/UAMS-Web/aether-email-builder/issues/21)). The `CampaignDispatcher` interface, the Sendy, mailer and log dispatchers, the approval step and the send action exist. Every send that goes out has a public [archive page](https://github.com/UAMS-Web/aether-email-builder#archive), one-off sends included ([#20](https://github.com/UAMS-Web/aether-email-builder/issues/20)).

## The flow

A campaign reaches a dispatcher only through these steps, in this order. The gate belongs to the add-on, not to the dispatcher, so a dispatcher added later cannot skip it.

1. **Preflight.** `CampaignPreflight` checks the saved campaign: the generic rules and every rule pack the host has added. Any blocker stops the send, and the person sees each one with its rule and authority, as on the preview page.
2. **Approval.** Someone who has never saved the campaign approves it, as it stands, once its sending fields are complete. The approval covers exactly what a send would freeze: the compiled message, the Sendy list IDs or a one-off's pasted addresses, the sender's name and addresses, the send time, the tracking and the title, and the values of any campaign and list fields the host names ([Preflight](Preflight.md#fields-an-approval-covers), since v0.5.0). Any later change to them, in the campaign, the list registry or the config, voids it.
3. **Freezing.** Sending writes the compiled subject, preheader, HTML and plain-text parts, the lists or a one-off's addresses, the sender, the send time, the tracking and the named fields' values to a send record, and uses the approval up, so another send needs another approval. A later edit to the campaign cannot change what was sent.
4. **Checking again when due.** The queued job runs the preflight once more, right before dispatching (since v0.5.0). It checks the campaign as it was frozen, with what its content blocks listed then, so an edit made since neither clears a blocker nor adds one, against the lists, the settings and the rules as they are now. A blocker stops the send. So does a campaign that has been deleted (`send.campaign_exists`), a sender removed from the approved senders or given another name or address (`send.sender_as_approved`), and a list that has been unpublished, deleted, given another Sendy ID or changed in a field the approval covers (`send.lists_as_approved`). Since v0.6.0 so do a campaign rejected after it was sent (`send.not_rejected`) and a listed item that is no longer public (`send.content_public`). The send record then says `blocked`, with each blocker's rule, message and authority. The approval is used up, so the campaign is approved again to be sent; a one-off keeps its pasted addresses.
5. **Dispatch.** The job hands the send record to the chosen dispatcher. It runs once and is never retried: a send the service may have taken is checked in the service, not tried again.
6. **Recording.** The add-on records the dispatcher's result, or its failure, on the send record. A send whose job died before the answer stays marked as possibly sent. Once a one-off send has an outcome, whatever it is, its addresses are reduced to their count and hash, and the campaign's pasted addresses are removed when they are the ones that were sent. A one-off sent by the mailer has its outcome once its last batch has ended, and a send that may have missed recipients keeps them in the record (see [Scheduled sends](#scheduled-sends)).

## What a dispatcher receives

The frozen send record, and nothing else. A dispatcher never reads the campaign entry and never compiles anything.

| Part | What it holds |
| --- | --- |
| Message | The compiled subject, preheader, HTML part and plain-text part, exactly as frozen. |
| Audience | The service's own list identifiers for a list send (Sendy), or a set of addresses already filtered against suppression for a one-off send (the mailer). |
| Sender | The from name and from address, taken from the approved sender list, and an optional reply-to address. No free-form from address reaches a dispatcher. |
| Schedule | Send now, or a time to send. The add-on holds a scheduled send itself and hands it over with no time once it is due, so a time reaches a dispatcher only when the job runs early. |
| Tracking | Aggregate-only by default; per-recipient tracking only with a recorded justification ([#18](https://github.com/UAMS-Web/aether-email-builder/issues/18)). |

## What a dispatcher must do

- **Send the message unchanged.** Two changes are allowed. The dispatcher fills the merge tag placeholders once per recipient with `MergeTagRegistry::fill()`, which gives a tag's fallback for a missing value and leaves no placeholder; a dispatcher whose service holds the recipients, as Sendy does, instead hands each per-recipient tag to the service's own personalization, with the tag's fallback, and fills each other tag once (below). It also replaces the unsubscribe placeholder (`aether-email-builder.unsubscribe_placeholder`, `[unsubscribe]` by default) with the recipient's own unsubscribe link, when the service does not do that itself. Sendy does; the mailer dispatcher writes its own link.
- **Carry the unsubscribe headers.** Every message has `List-Unsubscribe` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click` (RFC 8058).
- **Keep no subscriber.** A dispatcher stores no recipient address. The sending service, or the host's mail system, keeps the subscribers.

## What a dispatcher returns

A result naming:

- the service;
- the service's reference for the send, such as Sendy's campaign title or the mailer's `mailer:<record>`;
- the state the service reported: sent, scheduled or queued;
- the number of recipients, when the service reports it;
- the number of recipients the service refused one by one, such as a mailbox that does not exist.

The add-on writes the result to the send record. A send counts as sent only once a dispatcher has returned a result.

## How a dispatcher reports failure

A dispatcher that cannot hand the send over throws an exception naming the service, the send record and the service's own message, and it does not retry by itself. Nothing is recorded as sent.

It says which of two cases happened, because the person's next step differs:

- **Refused.** The service rejected the send, for example for a bad list identifier or a sender it does not accept. Nothing went out, so the send can be fixed and tried again.
- **Uncertain.** The service may have accepted the send but did not confirm it, for example after a timeout. The person checks the service before trying again, so no recipient gets the campaign twice.

## Lists, senders and the campaign's sending fields

**The list registry.** Each list a campaign can go to is an entry in the `list_collection` collection (`campaign_lists` by default), which the add-on ships, as it ships the campaign collection, unless the site has its own of that handle; either way the add-on serves the blueprint for it: the list's name, its ID in Sendy, and its last complaint rate, the share of the last send's recipients who reported it as spam. The entry's site is the site that owns the list. The registry records the list, never its members: subscribers stay in Sendy, and neither the registry nor a campaign has an address field. Sendy's API cannot create a list or report a complaint rate, so a list is made in Sendy and registered here by its ID, and the rate is entered after each send.

**Senders.** The `sending.senders` config lists the approved senders by handle, each a from name, a from address and a reply-to address. A campaign picks one; no free-form from address is offered.

**A campaign's Sending tab.** Whom it goes to: its lists, picked from the registry, or **Pasted addresses** for a one-off; its sender, and whether replies go to the campaign's author instead of the sender's reply address (the email stays from the sender); a send time, or none to go out when **Send campaign** is run; and its open and click tracking, aggregate-only by default, where per-recipient tracking needs a written reason. The editor asks for the reason, and approving or sending refuses per-recipient tracking without one, however the campaign was saved.

## Approving and sending

These entry actions on a campaign carry the flow. Approving and sending each have a permission in the role editor's Email Builder group, which a super user has:

| Action | Permission | What it does |
| --- | --- | --- |
| **Approve campaign** | **Approve campaigns** (`approve campaigns`) | Approves the campaign as it stands. Refused to anyone who has saved it, while its sending fields are incomplete, and while it has a preflight blocker. |
| **Reject campaign** | **Approve campaigns** | Rejects it with a reason. Refused to anyone who has saved it. Since v0.6.0 it also cancels a send of the campaign that still waits, and whoever made that send is emailed the reason; up to v0.5.1 the send went out all the same. A send that has already started may still go out, and the message says so. |
| **Recipients** | Editing the campaign | On a one-off campaign only: keeps the pasted addresses (one per line or separated by commas or semicolons, each an address or `Name <address>`), replacing any before; an empty paste removes them. They are kept apart from the campaign, so they never reach its files, and pasting counts as editing it, so the person who pastes cannot approve it. |
| **Send campaign** | **Send campaigns** (`send campaigns`) | Freezes it and queues its dispatch. A scheduled campaign waits in the queue until its time. |
| **Cancel scheduled send** | **Send campaigns** | Offered while a send waits for its time (since v0.5.0). The send does not go out, and its approval is given back, so an unchanged campaign can be sent again. |

The send dialog lists each reason the campaign cannot go yet: no approval or a voided one, a missing or unpublished list, a list of another site, a list with no Sendy list ID, no approved sender, a one-off with no pasted addresses or with lists still named, replies to an author with no email address, a send time that has passed or cannot be read, a send time the site's queue cannot hold a send until, and each preflight blocker with its rule and authority. Running it then is refused with the same reasons. A reason that names a block counts from 1 (since v0.6.0; from 0 before), in the order of the content: each set is a block, so is each run of text between sets, and a hidden set is not counted. Two sends of one campaign at once cannot both use its approval. A second send, with an approval of its own, does not replace one that still waits for its time: both go out. Since v0.6.0 the dialog says so when an earlier send is waiting; run **Cancel scheduled send** first to replace it. The add-on records every user who saves a campaign; none of them can approve or reject it.

Approvals and send records are JSON files on the filesystem disk the `sending.disk` config names (`local` by default), under `aether-email-builder/`. A send record holds the message, the Sendy list IDs or a one-off's addresses, the sender and what became of the send: `frozen`, `dispatching`, `sent`, `scheduled`, `queued`, `refused`, `uncertain`, `blocked` (a rule or a check stopped it when it was due), `canceled`, `not_queued` (the queue refused the job, nothing was sent, and the approval stands) or `not_dispatched`. A list send's record holds no recipient address. A one-off's pasted addresses are kept under `recipients/` until its send, and its record holds them only until the send has an outcome; then only their count and hash remain. The outcome of a sent one-off also counts the recipients dropped by suppression and those the mail server refused.

### Scheduled sends

Since v0.5.0 the add-on holds every scheduled send in the site's queue until its time, a list send included, and then has the service send it at once. Up to v0.4.0 a list send was handed to Sendy straight away and Sendy held it, so a change made after that was not caught. A scheduled send therefore does not appear in Sendy until it goes out, and it is canceled on the campaign, not in Sendy.

Sendy's five-minute marks do not limit the send time any more, since Sendy is given no time; any minute works. Leaving **Send at** empty does not send the campaign by itself: it goes out when someone runs **Send campaign**.

This needs two things of the site:

- **A queue that can hold a job.** The `database`, `redis` and `beanstalkd` drivers can. `sync`, `deferred`, `background` and `null` cannot, SQS holds a job for 15 minutes at most and not at all on a FIFO queue, and a `failover` connection can only when each connection it names can. Sending a scheduled campaign is refused where the default connection cannot hold it.
- **A queue worker that is running.** Nothing goes out without one. When the worker is down at the send time, the campaign goes out when the worker starts again, however late, after the same check; cancel the send first if it should not.

**A one-off goes out a batch at a time.** The mailer sends a one-off in batches of 50 recipients, each batch by a queued job of its own, so no job runs long enough to meet the queue worker's time limit (60 seconds by default, where the `pcntl` extension is present) unless the mail server takes more than about a second a message. The first job checks the send when it is due, fills every message once so that a campaign which cannot be filled sends nothing, and queues the first batch. Each batch marks itself before its first message goes out, sends, records how it ended and queues the next; the last one gives the send its outcome and removes the pasted addresses. The send record's counts are the sums of the batches.

**A batch whose job dies is never sent again**, because nobody may get the same email twice. A batch found marked but unfinished, whether its job was killed or ran a second time, is recorded as `uncertain`, and the batches after it still go out. When the send ends, its outcome is `uncertain` if any batch ended so, and it keeps the recipients who may have been missed (address and name, the one place a one-off's addresses outlive the send, so a person can act on them), with the count of messages known to have gone. A batch the mailer stops itself (the mail server closing the connection, for example) says how many of its messages went. The outcome does not say which messages of a dead batch went, because the mailer records nothing per message: every recipient of that batch is listed as possibly missed. The add-on does not send to them again; that is done by hand, after checking the mail server's log.

Each batch fits a worker's default limit, so a one-off needs no longer worker timeout than any other job. A site whose mail server takes more than about a second a message gives the worker a limit of at least 50 times that, and sets `retry_after` on the queue connection in `config/queue.php` above it: past `retry_after` (90 seconds by default) a second worker takes a job for dead while it still runs, which records its batch as `uncertain` and goes on to the next batch while the first worker is still sending. Restart the workers after changing either setting. On a synchronous (`sync`) queue there is no worker, so the whole send runs inside the web request and is bound by its time limit instead; a large one-off belongs on a real queue.

Since v0.6.0 the add-on also asks, when a send is due, whether each news item, person or event the email lists is still public. One that was unpublished or deleted stops the send, and the record names it. Something newer, or an edit to an item that is still public, does not: the email goes out as it was approved. Where a host registers its own source, that source answers the question; see [Email sets](Email-sets.md#content-sets). A send scheduled before the upgrade holds no identifiers to ask about, so its items are not checked: to have them checked, cancel it, then send the campaign again.

Since v0.6.0 the person who scheduled the send is emailed when it is stopped at its time, with the campaign's title and why: a rule or a check stopped it, the campaign was rejected, the sending service refused it, or an error came before the hand-over. The person who sends a campaign at once gets the same email. The email goes to the address on their user account, from the site's own mailer, through the queue. With no address on the account nobody is told, and the site's log says so.

A send that ends `uncertain`, scheduled or not, gets one email of its own, to the same person. It says that the campaign may have gone out, names the sending service, and asks them to look there before sending again. It does not repeat what the service answered.

A check that cannot be made when the send is due, such as a DNS lookup that fails, stops the send as a blocker does. Nothing goes out, and the campaign is approved and sent again.

A one-off scheduled under v0.4.0 or earlier still goes out from the queue after an upgrade, but it cannot be canceled on the campaign, and it is checked against the campaign as it is then, since that release did not keep the campaign's values.

## The dispatchers the add-on ships

The `sending.dispatcher` config chooses one ([Reference](Reference.md)); a host that binds its own `CampaignDispatcher` overrides it.

**Sendy** (`SendyDispatcher`) creates the campaign through Sendy's `/api/campaigns/create.php` on the installation the `signup` config names, and sends it at once. It can schedule one too, for a send handed over before its time.

- **Audience.** The record's Sendy list IDs, as `list_ids`.
- **Tracking.** Aggregate-only sends Sendy's anonymous open and click tracking (`2`); per-recipient sends `1`.
- **Schedule.** This applies only to a record handed over before its time, which the add-on's own scheduled sends never are. The time is given in `sending.sendy_timezone`, in Sendy's format (`January 4, 2027 9:05am`). Sendy schedules only on five-minute marks, so any other time is refused before Sendy is asked.
- **Merge tags.** Sendy holds the subscribers, so the app never sees a recipient's values. A tag mapped in `sending.sendy_merge_fields` becomes Sendy's tag for that field with the tag's fallback, such as `[FirstName,fallback=there]`. Any other tag is the same for every recipient, such as `{{ site_name }}`, and is filled once from the values frozen with the send, or gets its fallback. No `%%merge:` placeholder reaches Sendy.
- **Unsubscribe.** Sendy writes each recipient's link into `[unsubscribe]` and adds the unsubscribe headers itself; its API sets no header, so the add-on cannot add or test them.
- **Reference.** Sendy's answer names no campaign ID, so the dispatcher titles the campaign `<title> [send <record>]`, and that title is the reference by which the campaign is found in Sendy.
- **Failures.** Sendy's documented refusals, an HTTP 4xx and a campaign only drafted are refused. An answer that may follow a created campaign (`Unable to create and send campaign`, `Unable to schedule campaign`, `Unable to calculate totals`), an unknown or empty answer, an HTTP 5xx and no answer at all are uncertain.

**Mailer** (`MailerDispatcher`) sends a one-off send through the site's own Laravel mailer: one message to each recipient the record names. With `sending.dispatcher` set to `sendy`, the add-on hands a one-off send to it and a list send to Sendy (`RoutingDispatcher`).

- **Audience.** The record's own recipients, each an address with an optional name. A record holds lists or recipients, never both; the mailer refuses a send to lists, and Sendy refuses a one-off send. `Recipient::parse()` reads a pasted list: one entry per line, or separated by semicolons or by commas, each an address or `Name <address>`, where the name may be `Last, First` as an address book copies it. It drops a repeated address (case ignored) and refuses the paste, naming each entry that is not an address.
- **Suppression.** Before anything is built, each recipient who has followed a one-off unsubscribe link from the campaign's site is dropped, and the rest are checked in Sendy against every registered list of that site, several at a time; one unsubscribed, bounced or complained on any of them is dropped (`SendySuppression`). Both are counted in the outcome. A soft bounce, or an address on none of the lists that never unsubscribed, stays. If Sendy cannot answer for any of them, the send is refused and nobody is sent to; if every recipient is dropped, it is refused too. A host may bind its own `Suppression`.
- **Sender.** From is the approved sender, and Reply-To its reply address, or the campaign's author when the campaign asks for that.
- **Merge tags.** Each message is filled for its recipient: `first_name` from the recipient's name (the word after the comma in `Last, First`; since v0.6.0, the credentials and suffixes the add-on knows, such as `MD`, `PhD` or `Jr.`, are passed over after a comma, as in `Pat Doe, MD`, and any other is read as a name, and a family name with nothing else, such as `Doe, MD`, gets the fallback), every other tag from the values frozen with the send. A message that uses a tag no longer registered is refused before anything is sent.
- **Unsubscribe.** Each message carries the recipient's own link in place of `[unsubscribe]`, in both parts, and the `List-Unsubscribe` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click` headers, which the add-on's unsubscribe route answers. A one-off has no list of its own, so its link records that the address wants no more one-off sends from the site, then unsubscribes it from every registered list the site has when the link is followed (`SiteUnsubscribeLinks`). The record is a file under `opt-outs/<site>/` named by the SHA-256 of the lowercased address, so it holds no address; it is kept for good. A host may bind its own `UnsubscribeLinks`.
- **Tracking.** None: the mailer tracks nothing.
- **Batches.** 50 recipients to a batch, each by its own job; the opt-out check and the merge-tag fill run for the batch, and the fill of every message is also checked once before the first batch goes. The counts (sent, refused by the mail server, dropped for opting out) are the sums of the batches.
- **Failures.** A recipient the mail server refuses by name is skipped and counted; if it refused every one across the whole send, the send is refused. Any other mailer failure, including a timeout on the first message, stops that batch as uncertain, since the message in flight may have been taken; it says how many messages of the batch went, lists the recipients from the one in flight onward as possibly missed, and the mail server's text is kept with each address replaced by `[address]`. The batches after it still go out. A batch whose opt-out check cannot be made sends nobody in it and is listed as missed.

**Log** (`LogDispatcher`) writes each send to the log, by its record, title, list count, schedule and tracking, and sends nothing. It is for tests and for a site with no sending service yet.

## Adding a service

A host or a later release adds a service by writing a class that implements `CampaignDispatcher` to this contract and registering it with the add-on. It does not change the compiler, the preflight gate or the approval step. The add-on ships and tests only the two dispatchers above. Mailchimp, Constant Contact and an export of the compiled files were considered and not shipped; `docs/DECISIONS.md` records why.

## Reference

- [Reference](Reference.md): the settings the compiled message and the preflight rules use.
- [Preflight](Preflight.md): the rules the gate runs.
