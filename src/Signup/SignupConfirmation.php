<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Signup;

use InvalidArgumentException;
use JsonException;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\SiteLanguage;
use UAMSWeb\Aether\EmailBuilder\Mail\SignupConfirmationMail;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;

/**
 * Compiles the double opt-in confirmation email of a pending signup.
 *
 * The email is compiled by the campaign compiler, on the configured template and in the
 * sending site's brand, so it carries the same header, footer and guardrails as a campaign.
 * Its button is the signed confirmation link; the footer's unsubscribe link, which a
 * campaign leaves to the sending service, is the signed link that cancels the signup.
 */
final readonly class SignupConfirmation
{
    /**
     * The confirmation email's subject.
     */
    public const string SUBJECT = 'Confirm your subscription';

    /**
     * The composer.
     *
     * @param  CampaignCompiler  $compiler  The campaign compiler.
     * @param  EmailTemplateRegistry  $templates  The registered email templates.
     * @param  PublicBrand  $brands  Resolves the sending site's brand.
     * @param  SubscriberLinks  $links  Builds the signed links.
     * @param  SignupSettings  $settings  The signup settings.
     */
    public function __construct(
        private CampaignCompiler $compiler,
        private EmailTemplateRegistry $templates,
        private PublicBrand $brands,
        private SubscriberLinks $links,
        private SignupSettings $settings,
    ) {}

    /**
     * Compile the confirmation email for a pending signup.
     *
     * @throws InvalidArgumentException When the configured template is not registered.
     * @throws JsonException When the signup cannot be sealed into its link.
     */
    public function mail(PendingSignup $signup): SignupConfirmationMail
    {
        $template = $this->templates->find($this->settings->template);
        if (! $template instanceof EmailTemplate) {
            throw new InvalidArgumentException("The signup confirmation template '{$this->settings->template}' in `aether-email-builder.signup.template` is not a registered email template.");
        }

        $site = $this->brands->site($signup->site);
        $lists = implode(', ', array_map(fn (string $handle): string => $this->settings->lists[$handle]['label'] ?? $handle, $signup->lists));
        $blocks = [
            ['type' => 'email_heading', 'level' => 'h1', 'text' => self::SUBJECT],
            ['type' => 'email_text', 'text' => "Someone, we hope you, asked to receive {$lists} from {$this->brands->for($signup->site)->siteName} at this address.\n\nConfirm to start receiving it. Until you do, you will get nothing from us, and if you do not, this address is not kept."],
            ['type' => 'email_button', 'label' => 'Confirm subscription', 'url' => $this->links->confirm($signup)],
            ['type' => 'email_text', 'text' => 'If you did not ask for this, ignore this email or use the link at the bottom of it.'],
        ];

        $compiled = $this->compiler->compileBlocks($template, $blocks, $this->brands->for($signup->site), self::SUBJECT, '', SiteLanguage::tag($site));

        // Fill the unsubscribe placeholder with the cancellation link, escaped in the HTML part as the compiler escapes it
        $placeholder = $this->compiler->unsubscribePlaceholder();
        $cancel = $this->links->cancel($signup->site);
        $html = str_replace(array_unique([$placeholder, e($placeholder)]), e($cancel), $compiled->html->html);
        $text = str_replace($placeholder, $cancel, $compiled->text);

        return new SignupConfirmationMail(self::SUBJECT, $html, $text);
    }
}
