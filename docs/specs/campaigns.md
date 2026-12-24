# Campaigns: content model and compiler contract

This is the companion #17 asks for. It describes what a campaign holds and what compiling one promises. The preflight rule catalog joins it with the preflight gate.

## Content model

- **Collection.** Campaigns are entries of one collection, `campaigns` by default (`campaign_collection`). The site creates the collection; the add-on serves its blueprints.
- **One blueprint per template.** Each registered email template is a blueprint of the collection. Its fields are `title` (required, for the Control Panel), `subject` (required, the subject line), `preheader` (the preview text after the subject) and `email_builder` (the content).
- **Content.** `email_builder` is an `aether_email_content` field: rich text with the template's email sets. A save holding a set the template does not allow is refused, naming the set. The rich text offers bold, italic, links and lists only.
- **No raw HTML.** There is no set that takes HTML, and the campaign stores no compiled HTML. The rich text's HTML is written by the editor, never typed.
- **Images.** An image set needs an absolute `http` or `https` address and alternative text; a save without alternative text is refused.

## Compiler contract

`CampaignCompiler::compile(Entry $entry): CompiledCampaign` reads the entry's template from its blueprint, its content, subject and preheader (a localization inherits these from its origin), and its site. `compileBlocks()` is the same without the entry: given the template, blocks, brand values, subject, preheader and language, it always returns the same parts. It reads no request state.

The result carries:

| Part | What it holds |
| --- | --- |
| `subject` | The subject field, or the title when the subject is blank. |
| `preheader` | The preheader field. |
| `html` | The HTML document and its size in bytes (`CompiledEmail`), with the header, the blocks and the footer. |
| `text` | The plain-text part, written from the same blocks. |

Compiling refuses, with an `InvalidArgumentException` naming the problem:

- an entry whose blueprint is not a registered template;
- a block that is not a set the template allows;
- rich text holding an element other than a paragraph, line break, bold, italic, link or list, which content saved outside the editor could carry;
- an image with no alternative text;
- a button address that is not absolute `http`, `https` or `mailto`, or an image or logo address that is not absolute `http` or `https`.

## Header and footer

The header and footer come from the `BrandValues` the bound `BrandResolver` returns for the site and template. No campaign field reaches them.

| Place | What it shows |
| --- | --- |
| Header | The site's logo lockup when it has one, the site's name, and the parent entity's lockup or name for a site that is part of one. |
| Footer | The notices the template's profile calls for, the site's name and postal address, and an unsubscribe link whose address is the `unsubscribe_placeholder`. |

The text part carries the same: the site and parent names first, and the notices, name, address and unsubscribe placeholder last.

A site with no postal address compiles with the address left out. Sending such a campaign is what the preflight gate blocks, naming where the address is kept (`BrandValues::$postalAddressSource`).

## Text part

| Block | Text |
| --- | --- |
| Rich text | Its text, each link followed by its address in parentheses, list items marked `- `. |
| Heading | Its text. |
| Text | Its paragraphs. |
| Button | `Label: address`. |
| Image | Its alternative text in brackets. |
| Divider | A line of ten hyphens. |
| Spacer | Nothing. |
