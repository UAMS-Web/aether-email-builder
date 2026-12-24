The add-on's settings and the field it adds. Set them in `config/aether-email-builder.php`, which `php artisan vendor:publish --tag=aether-email-builder-config` copies to the host.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `email_blocks.disabled` | a list of email set handles | `[]` | Each listed set is not registered, so the Email Content field does not offer it. |

The page builder's `aether-page-builder.sets.disabled` list also turns off an email set it names, because the page builder's registry applies it to every instance, including the add-on's own.

The email set handles are `email_heading`, `email_text`, `email_button`, `email_image`, `email_divider` and `email_spacer`.

## The Email Content field

The fieldtype `aether_email_content` is a Bard field that offers the registered email sets and no page builder set. A page builder field offers no email set.

## Example

```php
// config/aether-email-builder.php
return [
    'email_blocks' => [
        'disabled' => ['email_spacer'],
    ],
];
```
