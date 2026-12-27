<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Templates;

use RuntimeException;
use Statamic\Facades\YAML;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Tracking;
use UAMSWeb\Aether\EmailBuilder\Links\LinkSettings;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\Rules\RegisteredMergeTags;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\ServiceProvider;

/**
 * Writes one campaign blueprint per registered template, so the blueprint is the lock.
 *
 * Statamic lists a collection's blueprints from YAML files only, so the blueprints
 * are written to a directory the add-on owns, which the provider serves as the
 * campaign collection's blueprint namespace. A file is rewritten only when its
 * content changes, and a file the add-on wrote for a template no longer registered
 * is removed. A file without the add-on's marker line is never touched.
 */
final class TemplateBlueprints
{
    /**
     * The handle of the field that holds a campaign's email content.
     */
    public const string CONTENT_FIELD = 'email_builder';

    /**
     * The formatting the content field's rich text offers: no headings, images, tables or code,
     * which the email sets or nothing at all cover. The compiler refuses rich text holding any
     * other element, since content saved outside the editor is not limited to these buttons.
     *
     * @var list<string>
     */
    public const array TEXT_BUTTONS = ['bold', 'italic', 'anchor', 'unorderedlist', 'orderedlist', 'removeformat'];

    /**
     * The first line of every blueprint file the add-on writes, which marks it as the add-on's to replace or remove.
     */
    public const string MARKER = '# Written by aether-email-builder from its template registry. Changes here are overwritten.';

    /**
     * The blueprint contents of a template.
     *
     * @param  EmailTemplate  $template  The template.
     * @param  int  $order  The template's position in the picker, starting at 1.
     * @return array<string, mixed> The contents Statamic reads from a blueprint file.
     */
    public static function contents(EmailTemplate $template, int $order): array
    {
        // Show the UTM values a blank field falls back to, and offer the approved senders
        $utm = LinkSettings::defaults(config('aether-email-builder.links'));
        $senders = Senders::fromConfig(config('aether-email-builder.sending.senders'));

        return [
            'title' => $template->label,
            'order' => $order,
            'tabs' => [
                'main' => [
                    'display' => 'Main',
                    'sections' => [[
                        'fields' => [
                            ['handle' => 'title', 'field' => ['type' => 'text', 'display' => 'Title', 'validate' => ['required', 'new \\'.RegisteredMergeTags::class]]],
                            ['handle' => 'subject', 'field' => ['type' => 'text', 'display' => 'Subject', 'instructions' => 'The subject line recipients see.', 'validate' => ['required', 'new \\'.RegisteredMergeTags::class]]],
                            ['handle' => 'preheader', 'field' => ['type' => 'text', 'display' => 'Preheader', 'instructions' => 'The preview text a mail client shows after the subject.', 'validate' => ['new \\'.RegisteredMergeTags::class]]],
                            ['handle' => self::CONTENT_FIELD, 'field' => [
                                'type' => 'aether_email_content',
                                'display' => 'Content',
                                'allowed_sets' => $template->sets,
                                'buttons' => self::TEXT_BUTTONS,
                            ]],
                        ],
                    ], [
                        'display' => 'Campaign tracking',
                        'instructions' => 'The UTM values added to every web link, so site analytics can count visits from this campaign. Leave one blank for the value shown. No per-recipient value is added.',
                        'fields' => [
                            ['handle' => 'utm_source', 'field' => ['type' => 'text', 'display' => 'UTM source', 'width' => 33, 'placeholder' => $utm['utm_source']]],
                            ['handle' => 'utm_medium', 'field' => ['type' => 'text', 'display' => 'UTM medium', 'width' => 33, 'placeholder' => $utm['utm_medium']]],
                            ['handle' => 'utm_campaign', 'field' => ['type' => 'text', 'display' => 'UTM campaign', 'width' => 33, 'placeholder' => 'The campaign slug']],
                        ],
                    ]],
                ],
                'sending' => [
                    'display' => 'Sending',
                    'sections' => [[
                        'instructions' => 'Who the campaign goes to and from, and when. It is sent only once it passes preflight and someone other than its author approves it.',
                        'fields' => [
                            ['handle' => CampaignSending::AUDIENCE_FIELD, 'field' => ['type' => 'button_group', 'display' => 'Send to', 'instructions' => 'Lists in Sendy, or a one-off to addresses you paste with the Recipients action. The pasted addresses are kept apart from the campaign and checked against every list of the site, so nobody who opted out gets it.', 'options' => [CampaignSending::TO_LISTS => 'Lists', CampaignSending::TO_ADDRESSES => 'Pasted addresses'], 'default' => CampaignSending::TO_LISTS]],
                            ['handle' => CampaignLists::CAMPAIGN_FIELD, 'field' => ['type' => 'entries', 'display' => 'Lists', 'instructions' => 'The lists in Sendy the campaign goes to, from the list registry.', 'collections' => [ServiceProvider::listCollection()], 'create' => false, 'mode' => 'select', 'if' => [CampaignSending::AUDIENCE_FIELD => 'equals '.CampaignSending::TO_LISTS]]],
                            ['handle' => 'sender', 'field' => ['type' => 'select', 'display' => 'Sender', 'instructions' => 'Who the campaign is from, from the approved senders.', 'options' => $senders->options(), 'clearable' => true]],
                            ['handle' => CampaignSending::REPLY_TO_AUTHOR_FIELD, 'field' => ['type' => 'toggle', 'display' => 'Replies go to the author', 'instructions' => "The email stays from the sender, and a reply goes to the campaign's author instead of the sender's reply address."]],
                            ['handle' => 'send_at', 'field' => ['type' => 'date', 'display' => 'Send at', 'instructions' => 'Approving the campaign does not send it: someone runs Send campaign. Leave this blank and it goes out then; set a time and it is held until that time, which can be any minute.', 'time_enabled' => true, 'mode' => 'single']],
                            ['handle' => 'tracking', 'field' => ['type' => 'button_group', 'display' => 'Open and click tracking', 'options' => [Tracking::Aggregate->value => 'Aggregate only', Tracking::PerRecipient->value => 'Per recipient'], 'default' => Tracking::Aggregate->value]],
                            ['handle' => 'tracking_justification', 'field' => ['type' => 'textarea', 'display' => 'Why per-recipient tracking', 'instructions' => 'Per-recipient tracking ties each open and click to a person, so it needs a recorded reason.', 'if' => ['tracking' => 'equals '.Tracking::PerRecipient->value], 'validate' => ['required_if:tracking,'.Tracking::PerRecipient->value]]],
                        ],
                    ]],
                ],
            ],
        ];
    }

    /**
     * Write the blueprint of every template to a directory, and remove the others.
     *
     * @param  string  $directory  The directory the campaign blueprints are served from.
     * @param  list<EmailTemplate>  $templates  The registered templates, in picker order.
     *
     * @throws RuntimeException When the directory or a file cannot be written.
     */
    public static function write(string $directory, array $templates): void
    {
        // Create the directory on first use
        if (! is_dir($directory) && ! @mkdir($directory, 0o755, true) && ! is_dir($directory)) {
            throw new RuntimeException("The email template blueprint directory '{$directory}' cannot be created.");
        }

        // Write each template's blueprint when its content differs
        $written = [];
        foreach ($templates as $index => $template) {
            $path = $directory.'/'.$template->handle.'.yaml';
            $yaml = self::MARKER."\n".YAML::dump(self::contents($template, $index + 1));
            $written[] = $path;

            if (is_file($path) && file_get_contents($path) === $yaml) {
                continue;
            }

            // Write beside the file, then move it into place, so a reader never sees half a file
            $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
            if (file_put_contents($temporary, $yaml) === false || ! rename($temporary, $path)) {
                @unlink($temporary);

                throw new RuntimeException("The blueprint of the email template '{$template->handle}' cannot be written to '{$path}'.");
            }
        }

        // Remove a blueprint the add-on wrote for a template that is no longer registered, and leave any other file
        foreach (glob($directory.'/*.yaml') ?: [] as $path) {
            if (! in_array($path, $written, true) && self::isWrittenByAddon($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Whether a file starts with the marker the add-on writes.
     *
     * @param  string  $path  The file.
     */
    private static function isWrittenByAddon(string $path): bool
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return false;
        }

        $first = fgets($handle);
        fclose($handle);

        return is_string($first) && rtrim($first, "\r\n") === self::MARKER;
    }
}
