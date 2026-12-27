# Email sets

The blocks a campaign is built from. This page covers the sets the add-on registers, the image set and its asset container, overriding a set's view, and turning a set off. Since v0.1.0; the asset container and the **Decorative** toggle since v0.2.0.

The add-on registers nine email sets: `email_heading`, `email_text`, `email_button`, `email_image`, `email_divider`, `email_spacer`, and the content sets `email_news`, `email_people` and `email_events`. The **Email Content** fieldtype (`aether_email_content`, a Bard field) offers them, and only them. They are kept in a registry of the add-on's own rather than the page builder's shared one, so a page builder field on a page never offers an email set.

Each set's fields are the fieldset `aether-email-builder::<handle>`, and each renders through the view `aether-email-builder::email.sets.<handle>`. A host overrides a view by placing its own copy at `resources/views/vendor/aether-email-builder/email/sets/<handle>.antlers.html`. The three content sets share one view, `aether-email-builder::email.content`.

## Content sets

A content set lists posts, people or events under a heading, each linked by its absolute address with the campaign's UTM values. It lists what is picked, in the order picked, or else, for a dated collection, the newest of the sending site, up to **How many** (3 by default, 10 at most). Up to 10 can be picked. A collection without dates, such as people, lists nothing until something is picked or a category is chosen. The newest also leave out what the collection keeps out of listings (a future or past date it does not show publicly) and entries that redirect. The default sources do not apply Statamic's page protection, so a protected entry's title and summary are listed like any other; a site that protects pages registers its own source. A set that lists nothing writes nothing, and preflight warns of it, as it warns of a pick that is not published on the sending site.

The content is read when the campaign is compiled, so it is part of what is approved and frozen for the send. Where it comes from is the `content` config, or a source the host registers with `ContentSources::register()`; see [Reference](Reference.md). A set with no source is not offered to editors, which is so for events until the host registers one.

Since v0.6.0 a scheduled send asks again, when it is due, whether what it lists is still public, and does not go out if an item is not. The default sources answer this by whether the entry is published on the sending site. They do not read page protection, here or when they list, so a site that protects pages registers its own source. **A host's own source answers only if it is changed to**: until then it works as before, and its items are not checked when the send is due. Two changes do it:

- Give each `ContentItem` an `id`, whatever the source can find the item by later, such as an entry ID.
- Implement `ChecksListedContent` in place of `ContentSource`, which adds one method. It says whether that one item is still public, by the same rules `select()` applies, and not whether the set would list it today.

```php
final class SiteNewsSource implements ChecksListedContent
{
    // available(), fields() and select() as before, with `id: $entry->id()` on each ContentItem

    public function mayStillList(string $id, Site $site): bool
    {
        $entry = Entry::find($id)?->in($site->handle());

        return $entry !== null && $this->isPublic($entry);
    }
}
```

A source that throws, or that is no longer registered, stops the send too, since nothing can then say whether its items are public.

The image set takes the address of a hosted image, its alternative text, and a **Decorative** toggle. A decorative image adds nothing a reader needs: its alternative text is written empty on purpose, so screen readers skip it, and the text part leaves it out. Any other image needs alternative text to save.

To pick images from an asset container instead, name it as `email_blocks.image_container`. The set then offers an asset field on that container in place of its URL field, and the compiler sends each image at the width it is shown at:

- The image must be a JPEG, PNG or GIF; any other file, an SVG included, is refused at save.
- A JPEG or PNG is resized by Glide to the content column's 536 pixels, or its own width when narrower, with a 2x source (`srcset`) for high-density screens when the image is wide enough to give one. Both addresses are under the sending site's address.
- A GIF is sent as uploaded from the container's public URL, since resizing keeps only an animated GIF's first frame, so a container holding GIFs needs public URLs.
- The image carries `width`, `height` and `border="0"` attributes, which Outlook reads, and a style that keeps its shape on a narrow screen. An image given by URL has no known height, so only its width is written.

- The URL field stays when no container is named, because on a host with more than one container an asset field naming none cannot load, and with it the whole email content field.
- A setting that names no existing container also keeps the URL field, and is logged once as a warning naming the value.
- The swap is made each time the field loads; the fieldset itself keeps its URL field, so a host's own version of it keeps its other fields, and saving it in the Control Panel saves no asset field.
- Every image needs an asset from the container to save, so one saved with a URL before the container was named is picked again; until then it still compiles from its URL. An asset from another container is refused at save, naming it.
- A campaign whose image is no longer in the container is refused when it is compiled, naming the image and the setting.

```php
// config/aether-email-builder.php
'email_blocks' => [
    'image_container' => 'email_images',
],
```

To turn a set off, list its handle in the published config. A handle listed in the page builder's `aether-page-builder.sets.disabled` list is turned off here too, because the registry applies that list to every instance:

```php
// config/aether-email-builder.php
'email_blocks' => [
    'disabled' => ['email_spacer'],
],
```

## Reference

- [Reference](Reference.md): the `email_blocks` settings.
- [Email templates](Email-templates.md): which sets each template allows.
