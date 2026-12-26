<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Links\LinkSettings;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;

/**
 * What a campaign is compiled from: its template, blocks, brand values, subject, preheader, language, link settings and web version address.
 *
 * Reading these from an entry is separate from compiling them, so the preflight
 * gate can check a campaign whose blocks do not compile.
 */
final readonly class CampaignSource
{
    /**
     * Hold what a campaign is compiled from.
     *
     * @param  EmailTemplate  $template  The campaign's template.
     * @param  list<array<string, mixed>>  $blocks  The blocks, as {@see EmailCompiler::rows()} takes them.
     * @param  BrandValues  $brand  The sending site's brand values.
     * @param  string  $subject  The subject line.
     * @param  string  $preheader  The preview text a mail client shows after the subject.
     * @param  string  $lang  The language of the content, as a BCP 47 tag.
     * @param  LinkSettings  $links  The site a relative link is resolved against, and the UTM values; none by default.
     * @param  string|null  $webVersion  The address of the campaign's archive page, linked above the header; null for no link.
     */
    public function __construct(
        public EmailTemplate $template,
        public array $blocks,
        public BrandValues $brand,
        public string $subject,
        public string $preheader = '',
        public string $lang = 'en',
        public LinkSettings $links = new LinkSettings,
        public ?string $webVersion = null,
    ) {}
}
