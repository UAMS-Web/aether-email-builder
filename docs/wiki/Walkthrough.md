By the end of this page you will have a campaign built from email blocks, compiled with your site's header and footer, checked by the preflight rules, shown on its preview page, and mailed to your own inbox as a test. Nothing goes to a list: sending a campaign to lists, after approval, is in [Dispatchers](Dispatchers.md).

It assumes the add-on is installed (see [Installation (README)](https://github.com/UAMS-Web/aether-email-builder#installation)) in a Statamic 6.43.2 or later site where you can sign in to the Control Panel as a super user.

## 1. Find the campaigns collection

The add-on ships a **Campaigns** collection (handle `campaigns`), so it is already under **Collections** in the Control Panel; there is nothing to create. If your site already has a collection with that handle, the add-on uses yours instead.

The collection needs no blueprint of its own: the add-on supplies one blueprint per email template, starting with **Newsletter**. A different handle works too if you set `campaign_collection` in the config.

**Note:** on a Statamic release before 6.45.0, opening the collection fails with `Undefined array key 0`. See [Troubleshooting](Troubleshooting.md#undefined-array-key-0-when-opening-the-campaigns-collection).

## 2. Give your site its brand values

Publish the config (`php artisan vendor:publish --tag=aether-email-builder-config`) and fill in the `brand.default` entry: the logo address and its alternative text, the parent entity's name if there is one, and the postal address.

```php
// config/aether-email-builder.php
'brand' => [
    'default' => [
        'logo_url' => 'https://example.com/email/logo.png',
        'logo_alt' => 'Example Health logo',
        'parent_name' => 'Example University',
        'postal_address' => "100 Main Street\nSpringfield, AR 72000",
    ],
],
```

Every campaign's header and footer come from these values, never from the campaign. Without a postal address, every campaign compiles with the address left out, and the preflight check blocks it.

## 3. Write a campaign

Open the **Campaigns** collection and create an entry. When the collection has more than one template, Statamic asks for a blueprint: pick **Newsletter**. Fill in:

- **Title**: a name for the campaign in the Control Panel.
- **Subject** and **Preheader**: what the inbox shows. The preheader is the short line after the subject.
- **Content**: add blocks with the field's set picker. Newsletter offers a heading, text, a button, an image, a divider and a spacer. It also offers News and People where the site has the collections they read (`posts` and `people` by default), and Events once the site registers a source for it.

The text block takes bold, italic, links and lists. An image block needs an image address and its alternative text, and a button needs a label and an address; the entry will not save without them. A button's address must be an absolute `http`, `https` or `mailto` address, and an image's an `http` or `https` one; any other stops the campaign compiling, which the preview reports as a blocker.

Save the entry.

## 4. Preview and check it

Open the entry's actions menu and choose **Preview email**. The preview page shows:

- **Preflight**: every blocker and warning, each with its rule and the authority it enforces. A blocker would stop the campaign being sent.
- **Email**: the subject and the compiled email, with your logo in the header and your address and an unsubscribe link in the footer.

Since v0.2.0, the toolbar above the email switches to the plain-text part made from the same blocks, narrows the email to a phone's width, shows it in dark mode, and downloads the HTML and the text as files for anyone reviewing the campaign outside the Control Panel. A downloaded file is marked as a preview and its unsubscribe link points at a sample address, so it cannot be sent as it is.

Fix what the preflight lists, save, and preview again. The preview always shows the campaign as last saved.

## 5. Send yourself a test

Since v0.2.0. Choose **Send test email** from the entry's actions menu. The form is filled with your own address; add up to four more, separated by commas, spaces or new lines, and choose **Send test**. When the mailer fails partway, the message says how many tests went and which address it failed on, and that test counts toward the hourly limit (since v0.6.0).

Each address gets its own message through the site's mailer, with `[Test] ` before the subject and a banner above the campaign, so it cannot be mistaken for a real send. Its unsubscribe link points at a sample address. A user other than a super user needs the **Send campaign test emails** permission to see the action.

## After the send

Every sent campaign has a public page at `<your site>/email-archive/<campaign id>`, which the email's **View this email in your browser** link opens. It shows the email as it was sent, and is public for a one-off send too. The [README](https://github.com/UAMS-Web/aether-email-builder#archive) says how to put it inside your site's layout or turn it off.

## Go further

- [Reference](Reference.md): the palette, preflight limits, extra templates and the other settings.
- [Preflight](Preflight.md): the rules, and how a host adds its own.
- [Dispatchers](Dispatchers.md): how a checked campaign will be handed to a sending service.
