# Merge tags

A merge tag puts a value for each recipient into a campaign, such as their first name. This page covers the tags the add-on registers, how a tag is checked, compiled and filled, and how a host adds one. Since v0.2.0.

A campaign greets each recipient by name with a merge tag, written in any text of its content as `{{ first_name }}` (the spaces are optional). The add-on registers two, both non-clinical:

| Tag | Value | Fallback |
| --- | --- | --- |
| `{{ first_name }}` | The recipient's first name. | `there` |
| `{{ site_name }}` | The name of the site the campaign is sent from. | `us` |

Saving a campaign whose title, subject, preheader or content uses a tag that is not registered fails, naming the tag and the field, so no email goes out with a tag nobody fills; so does a tag in a link's address, where a recipient's value would change the link. Compiling turns each registered tag into one placeholder, `%%merge:first_name%%`, in the subject, preheader, HTML part and plain-text part of the frozen message. The send fills every placeholder once per recipient through `MergeTagRegistry::fill()`, escaping the value in the HTML part; a recipient with no value for a tag gets the tag's fallback, never an empty string. A Sendy send hands each tag mapped to a Sendy field to Sendy's own personalization with its fallback, and fills each other tag once ([Dispatchers](Dispatchers.md)). The preview, its downloads and a test send show each tag's sample value.

A host adds a tag from its own provider's `boot()`, with a handle, a description, a sample and a fallback:

```php
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTag;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;

app(MergeTagRegistry::class)->register(new MergeTag('department', "The recipient's department.", 'Cardiology', 'your department'));
```

The placeholders are the add-on's own, so neither the sending service nor Antlers reads them. Two links are the sending service's instead and pass through the compiler untouched: the footer's unsubscribe link, whose address is `unsubscribe_placeholder` (`[unsubscribe]`, Sendy's), and Sendy's view-in-browser link, `[webversion]`, which written in a campaign's text reaches Sendy as written. The add-on's own view-in-browser link, above the header, goes to the campaign's [archive page](https://github.com/UAMS-Web/aether-email-builder#archive) instead, and is no placeholder. The archive page shows each tag's value shared by everyone, or its fallback.

## Reference

- [Dispatchers](Dispatchers.md): where the send fills each placeholder.
