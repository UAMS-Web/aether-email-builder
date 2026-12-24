<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;

/**
 * Lists the registered email templates. Statamic registers it from `src/Commands`.
 */
#[Description('List the registered email templates with their layout view and allowed sets')]
#[Signature('aether-email-builder:templates')]
class ListTemplates extends Command
{
    /**
     * Print one row per template.
     *
     * @param  EmailTemplateRegistry  $templates  The template registry.
     * @return int The exit status.
     */
    public function handle(EmailTemplateRegistry $templates): int
    {
        // Build a row per template
        $rows = array_map(fn (EmailTemplate $template): array => [
            $template->handle,
            $template->label,
            $template->layout,
            implode(', ', $template->sets),
            $template->profile,
        ], $templates->all());

        $this->table(['Handle', 'Label', 'Layout', 'Allowed sets', 'Profile'], $rows);

        return self::SUCCESS;
    }
}
