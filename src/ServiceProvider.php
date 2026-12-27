<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder;

use Closure;
use DateTimeZone;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Collection as IlluminateCollection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Statamic\Actions\Action;
use Statamic\Auth\User;
use Statamic\Contracts\Entries\Collection as CollectionContract;
use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Entries\Collection as EntryCollection;
use Statamic\Entries\Entry;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Permission;
use Statamic\Facades\Site;
use Statamic\Facades\User as Users;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Statamic;
use Statamic\Tags\Tags;
use UAMSWeb\Aether\EmailBuilder\Actions\ApproveCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\CancelScheduledSend;
use UAMSWeb\Aether\EmailBuilder\Actions\PreviewCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\RejectCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\SendCampaign;
use UAMSWeb\Aether\EmailBuilder\Actions\SendTestEmail;
use UAMSWeb\Aether\EmailBuilder\Actions\SetCampaignRecipients;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver;
use UAMSWeb\Aether\EmailBuilder\Brand\ConfigBrandResolver;
use UAMSWeb\Aether\EmailBuilder\Collections\ShippedCollections;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\EmailCompiler;
use UAMSWeb\Aether\EmailBuilder\Compiler\EmailPalette;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSources;
use UAMSWeb\Aether\EmailBuilder\Dispatch\CampaignDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\LogDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\MailerDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\RoutingDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Senders;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendyDispatcher;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SendySuppression;
use UAMSWeb\Aether\EmailBuilder\Dispatch\SiteUnsubscribeLinks;
use UAMSWeb\Aether\EmailBuilder\Dispatch\Suppression;
use UAMSWeb\Aether\EmailBuilder\Dispatch\UnsubscribeLinks;
use UAMSWeb\Aether\EmailBuilder\Dns\DnsResolver;
use UAMSWeb\Aether\EmailBuilder\Dns\SystemDnsResolver;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignLists;
use UAMSWeb\Aether\EmailBuilder\MergeTags\MergeTagRegistry;
use UAMSWeb\Aether\EmailBuilder\Preflight\CampaignPreflight;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightRules;
use UAMSWeb\Aether\EmailBuilder\Preflight\Rules\GenericRules;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;
use UAMSWeb\Aether\EmailBuilder\Sending\SendStore;
use UAMSWeb\Aether\EmailBuilder\Signup\SendyClient;
use UAMSWeb\Aether\EmailBuilder\Signup\SignupSettings;
use UAMSWeb\Aether\EmailBuilder\Tags\Campaigns;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;
use UAMSWeb\Aether\EmailBuilder\Templates\TemplateBlueprints;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. It shares the {@see EmailSets} registry, which it fills when it
 * registers, and the {@see EmailTemplateRegistry}, whose templates it serves as the
 * campaign collection's blueprints.
 * Statamic finds the email content fieldtype, each set's fieldset and the
 * views in the add-on's `src` and `resources` folders, the last two under the
 * `aether-email-builder` namespace, so none is listed here.
 */
class ServiceProvider extends AddonServiceProvider
{
    /**
     * The templates the add-on ships, by handle.
     *
     * @var array<string, array{label: string, layout: string, sets: list<string>, profile: string}>
     */
    public const array BUILT_IN_TEMPLATES = [
        'newsletter' => [
            'label' => 'Newsletter',
            'layout' => 'aether-email-builder::email.layouts.newsletter',
            'sets' => ['email_heading', 'email_text', 'email_button', 'email_image', 'email_divider', 'email_spacer', 'email_news', 'email_people', 'email_events'],
            'profile' => 'newsletter',
        ],
    ];

    /**
     * The add-on's routes: in the Control Panel, a campaign's preview page, the email it frames, and its parts as
     * downloads; under Statamic's action prefix, the public signup form's submission, its confirmation, the
     * preference center and the unsubscribe landings; at
     * each site's address, a sent campaign's archive page.
     *
     * @var array<string, string>
     */
    protected $routes = [
        'cp' => __DIR__.'/../routes/cp.php',
        'actions' => __DIR__.'/../routes/actions.php',
        'web' => __DIR__.'/../routes/web.php',
    ];

    /**
     * The entry actions: opening a campaign's preview page, mailing it as a test, keeping a
     * one-off campaign's recipients, approving or rejecting it, sending it, and canceling a scheduled send.
     *
     * @var list<class-string<Action>>
     */
    protected $actions = [
        PreviewCampaign::class,
        SendTestEmail::class,
        SetCampaignRecipients::class,
        ApproveCampaign::class,
        RejectCampaign::class,
        SendCampaign::class,
        CancelScheduledSend::class,
    ];

    /**
     * The Antlers tags: `{{ campaigns:form }}`, the public signup form.
     *
     * @var list<class-string<Tags>>
     */
    protected $tags = [
        Campaigns::class,
    ];

    /**
     * The Vite build of the Control Panel assets. `input` and `publicDirectory`
     * must match `vite.config.js`; the built files are committed under
     * `resources/dist`.
     *
     * @var array{input: list<string>, publicDirectory: string}
     */
    // A property default holds no executable line, so coverage reports each item as uncovered
    // although tests/Unit/ViteBuildTest.php pins the whole array against vite.config.js.
    // The one marker below removes all four item mutants, for that one reason.
    // check-mutate-ignore-breadth reports a marker that removes more than one, so it is recorded
    // in tests/mutate-ignore-breadth.baseline.json; remove that entry when the marker goes.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $vite = [
        'input' => [
            'resources/js/cp.js',
            'resources/css/cp.css',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    /**
     * Share one email set registry across the application.
     */
    #[\Override]
    public function register(): void
    {
        // Ship the campaign and list collections, unless the site has its own of a handle
        $this->app->extend(CollectionRepository::class, static fn (CollectionRepository $repository): CollectionRepository => new ShippedCollections($repository, self::shippedCollections(...)));

        // Share one set registry and one template registry
        $this->app->singleton(EmailSets::class);
        $this->app->singleton(EmailTemplateRegistry::class);

        // Share one merge tag registry, holding the defaults; a host adds its own from its boot()
        $this->app->singleton(MergeTagRegistry::class, MergeTagRegistry::withDefaults(...));
        $this->app->singleton(ContentSources::class, fn (): ContentSources => ContentSources::fromConfig(config('aether-email-builder.content')));

        // Read brand values from the config unless the host binds its own resolver, and compile
        // campaigns with the configured palette and unsubscribe placeholder
        $this->app->bindIf(BrandResolver::class, fn (): BrandResolver => new ConfigBrandResolver(config('aether-email-builder.brand')));
        $this->app->bind(CampaignCompiler::class, fn (Application $app): CampaignCompiler => new CampaignCompiler(
            $app->make(EmailCompiler::class),
            $app->make(EmailTemplateRegistry::class),
            $app->make(BrandResolver::class),
            EmailPalette::fromConfig(config('aether-email-builder.palette')),
            self::unsubscribePlaceholder(),
            $app->make(MergeTagRegistry::class),
            $app->make(ContentSources::class),
        ));

        // Check campaigns against the add-on's generic rules, and any pack the host adds in its own boot()
        $this->app->singleton(PreflightRules::class, fn (): PreflightRules => (new PreflightRules)->add(
            GenericRules::fromConfig(config('aether-email-builder.preflight')),
        ));
        $this->app->bind(CampaignPreflight::class, fn (Application $app): CampaignPreflight => new CampaignPreflight(
            $app->make(CampaignCompiler::class),
            $app->make(PreflightRules::class),
        ));

        // Read the signup settings once, and reach Sendy with them
        $this->app->singleton(SignupSettings::class, fn (): SignupSettings => SignupSettings::fromConfig(config('aether-email-builder.signup')));
        $this->app->bind(function (Application $app): SendyClient {
            $settings = $app->make(SignupSettings::class);

            return new SendyClient($app->make(Factory::class), (string) $settings->sendyUrl, (string) $settings->apiKey);
        });

        // Read the approved senders once
        $this->app->singleton(Senders::class, fn (): Senders => Senders::fromConfig(config('aether-email-builder.sending.senders')));

        // Look up sending domains' DNS records through PHP's resolver, unless the host binds its own
        $this->app->bindIf(DnsResolver::class, SystemDnsResolver::class);

        // Keep approvals and frozen sends on the configured disk
        $this->app->singleton(static function (): SendStore {
            $disk = config('aether-email-builder.sending.disk', 'local');
            if (! is_string($disk) || $disk === '') {
                throw new InvalidArgumentException('The `aether-email-builder.sending.disk` config must name a filesystem disk.');
            }

            return new SendStore(Storage::disk($disk));
        });

        // Send a one-off through the site's mailer, after checking every list of its site for
        // opt-outs, with a link that leaves them all; a host may bind its own check or links
        $this->app->bindIf(Suppression::class, SendySuppression::class);
        $this->app->bindIf(UnsubscribeLinks::class, SiteUnsubscribeLinks::class);
        $this->app->bind(MailerDispatcher::class, fn (Application $app): MailerDispatcher => new MailerDispatcher(
            $app->make(Mailer::class),
            $app->make(MergeTagRegistry::class),
            $app->make(UnsubscribeLinks::class),
            self::unsubscribePlaceholder(),
            $app->make(Suppression::class),
        ));

        // Hand frozen sends to the configured dispatcher, unless the host binds its own
        $this->app->bindIf(CampaignDispatcher::class, fn (Application $app): CampaignDispatcher => self::dispatcher($app));

        // Fill the set registry now, so a template registered from any provider's boot() can be
        // checked against it. The site's own config file is loaded by now; the add-on's default
        // for the list, merged later, is empty.
        $this->app->make(EmailSets::class)->register(config('aether-email-builder.email_blocks.disabled', []));
    }

    /**
     * Record the signed-in user, or the entry's last editor, as a contributor to a saved campaign.
     *
     * @param  mixed  $entry  The saved entry.
     */
    public static function recordContributor(mixed $entry): void
    {
        $collection = $entry instanceof Entry ? $entry->collection() : null;
        if (! $entry instanceof Entry || ! $collection instanceof EntryCollection || $collection->handle() !== self::campaignCollection()) {
            return;
        }

        $user = Users::current();
        $userId = $user instanceof User ? $user->getAuthIdentifier() : $entry->get('updated_by');
        $campaignId = $entry->id();
        if ((is_string($userId) || is_int($userId)) && (string) $userId !== '' && is_string($campaignId)) {
            app(SendStore::class)->addContributor($campaignId, (string) $userId);
        }
    }

    /**
     * Drop a campaign's pasted addresses once it is deleted or set to go to lists.
     *
     * @param  mixed  $entry  The saved or deleted entry; anything but a campaign is ignored.
     * @param  bool  $deleted  Whether the entry was deleted.
     */
    public static function forgetPastedRecipients(mixed $entry, bool $deleted): void
    {
        $collection = $entry instanceof Entry ? $entry->collection() : null;
        if (! $entry instanceof Entry || ! $collection instanceof EntryCollection || $collection->handle() !== self::campaignCollection()) {
            return;
        }

        $campaignId = $entry->id();
        if (is_string($campaignId) && ($deleted || ! CampaignSending::isOneOff($entry))) {
            app(SendStore::class)->setRecipients($campaignId, []);
        }
    }

    /**
     * Register the add-on's templates and the site's configured ones, and serve their blueprints.
     *
     * Statamic runs this once every provider has booted, so a template a site registered from
     * its own provider's boot() is already in the registry, and the built-in template of the
     * same handle is left to it, as it is to a configured template of that handle. A built-in
     * template allows only the sets still on, and is left out when none is.
     */
    public function bootAddon(): void
    {
        $templates = $this->app->make(EmailTemplateRegistry::class);

        // Turn a list's complaint review off when a new rate is entered without it
        Event::listen(EntrySaving::class, static function (EntrySaving $event): void {
            CampaignLists::resetReviewOnNewRate($event->entry);
        });

        // Remember everyone who saves a campaign, so none of them can review it
        Event::listen(EntrySaved::class, static function (EntrySaved $event): void {
            self::recordContributor($event->entry);
            self::forgetPastedRecipients($event->entry, deleted: false);
        });

        // Keep no pasted address for a campaign that is gone, or no longer sent to pasted addresses
        Event::listen(EntryDeleted::class, static function (EntryDeleted $event): void {
            self::forgetPastedRecipients($event->entry, deleted: true);
        });

        // Offer the test-send, approval and send permissions on the role editor, apart from viewing a campaign
        Permission::extend(static function (): void {
            Permission::group('aether_email_builder', __('Email Builder'), static function (): void {
                Permission::register(SendTestEmail::PERMISSION)
                    ->label(__('Send campaign test emails'))
                    ->description(__('Mail a campaign, as saved, to a few addresses as a test.'));
                Permission::register(ApproveCampaign::PERMISSION)
                    ->label(__('Approve campaigns'))
                    ->description(__('Approve or reject a campaign someone else wrote; nobody approves their own.'));
                Permission::register(SendCampaign::PERMISSION)
                    ->label(__('Send campaigns'))
                    ->description(__('Send an approved campaign, or cancel its scheduled send.'));
            });
        });

        // Register the site's configured templates, which may replace a built-in one
        $this->registerConfiguredTemplates($templates, config('aether-email-builder.templates', []));

        // Register the built-in templates the site has not registered itself, with the sets still on
        $offered = $templates->offeredSets();
        foreach (self::BUILT_IN_TEMPLATES as $handle => $template) {
            $sets = array_values(array_intersect($template['sets'], $offered));
            if (! $templates->has($handle) && $sets !== []) {
                $templates->register($handle, $template['label'], $template['layout'], $sets, $template['profile']);
            }
        }

        // Offer the email, its text part and its preflight result beside the entry in live preview,
        // which Statamic shows only for a collection with a route
        // Statamic groups its action routes under this prefix as set, so null or an empty one means none
        $action = config('statamic.routes.action', '!');
        $action = trim(is_string($action) ? $action : '', '/');

        $prefix = ($action === '' ? '' : '/'.$action).'/aether-email-builder/preview/';
        Collection::addPreviewTargets(self::campaignCollection(), [
            ['label' => 'Email', 'format' => $prefix.'email', 'refresh' => true],
            ['label' => 'Plain text', 'format' => $prefix.'text', 'refresh' => true],
            ['label' => 'Preflight', 'format' => $prefix.'preflight', 'refresh' => true],
        ]);

        // Serve the written blueprints as the campaign collection's, and the list blueprint as the list collection's
        $directory = self::templateBlueprintDirectory();
        Blueprint::addNamespace('collections.'.self::campaignCollection(), $directory);
        Blueprint::addNamespace('collections.'.self::listCollection(), __DIR__.'/../resources/blueprints/lists');

        // Write them once every add-on has booted. Statamic runs each add-on's bootAddon() inside
        // one of Laravel's booted callbacks; a callback added there runs at once, while Statamic
        // has not finished booting, and again after the rest, once it has. Only the second run
        // writes, so a template another add-on registers from its own bootAddon() is written
        // too. Outside a boot, as when this method is called again, the one run writes.
        $this->app->booted(function () use ($directory, $templates): void {
            if (Statamic::hasBooted()) {
                TemplateBlueprints::write($directory, $templates->all());
            }
        });
    }

    /**
     * The unsubscribe link placeholder the sending service fills in, from the `unsubscribe_placeholder` config.
     *
     * @throws InvalidArgumentException When the config value is not text.
     */
    public static function unsubscribePlaceholder(): string
    {
        $placeholder = config('aether-email-builder.unsubscribe_placeholder', '[unsubscribe]');
        if (! is_string($placeholder) || trim($placeholder) === '') {
            throw new InvalidArgumentException('The `aether-email-builder.unsubscribe_placeholder` config must be the text the sending service replaces with the unsubscribe link.');
        }

        return trim($placeholder);
    }

    /**
     * The dispatcher the `sending.dispatcher` config names.
     *
     * @param  Application  $app  The application.
     *
     * @throws InvalidArgumentException When the config names no dispatcher the add-on ships, or a Sendy setting is not text.
     */
    public static function dispatcher(Application $app): CampaignDispatcher
    {
        $sending = config('aether-email-builder.sending');
        $sending = is_array($sending) ? $sending : [];

        return match ($sending['dispatcher'] ?? 'sendy') {
            'log' => new LogDispatcher($app->make(LoggerInterface::class)),
            'sendy' => new RoutingDispatcher(self::sendyDispatcher($app, $sending), $app->make(MailerDispatcher::class)),
            default => throw new InvalidArgumentException('The `aether-email-builder.sending.dispatcher` config must be `sendy` or `log`.'),
        };
    }

    /**
     * The handle of the campaign collection.
     */
    public static function campaignCollection(): string
    {
        $handle = config('aether-email-builder.campaign_collection');

        return is_string($handle) && $handle !== '' ? $handle : 'campaigns';
    }

    /**
     * The collections the add-on ships, the campaign and list collections, each with its set-up, by handle.
     *
     * @return array<string, Closure(CollectionContract): CollectionContract>
     */
    public static function shippedCollections(): array
    {
        return [
            self::campaignCollection() => self::defineShippedCollection(...),
            self::listCollection() => self::defineShippedCollection(...),
        ];
    }

    /**
     * Set up a collection the add-on ships: in every site, with no route, titled from its handle in
     * headline case, so `campaign_lists` reads Campaign Lists.
     *
     * @param  CollectionContract  $collection  The collection, made with its handle.
     */
    public static function defineShippedCollection(CollectionContract $collection): CollectionContract
    {
        if ($collection instanceof EntryCollection) {
            $handle = $collection->handle();
            $collection->title(Str::headline(is_string($handle) ? $handle : ''));
            $sites = Site::all();
            $collection->sites($sites instanceof IlluminateCollection ? $sites->keys()->all() : []);
        }

        return $collection;
    }

    /**
     * The handle of the list collection, whose entries register the sending service's lists.
     */
    public static function listCollection(): string
    {
        $handle = config('aether-email-builder.list_collection');

        return is_string($handle) && $handle !== '' ? $handle : 'campaign_lists';
    }

    /**
     * The directory the templates' blueprints are written to.
     */
    public static function templateBlueprintDirectory(): string
    {
        $directory = config('aether-email-builder.template_blueprint_directory');

        return is_string($directory) && $directory !== '' ? rtrim($directory, '/\\') : storage_path('framework/aether-email-builder/blueprints');
    }

    /**
     * The Sendy dispatcher, reaching the installation `signup` names.
     *
     * @param  Application  $app  The application.
     * @param  array<mixed>  $sending  The `sending` config.
     *
     * @throws InvalidArgumentException When the merge field map or the timezone is not shaped as the config file describes.
     */
    private static function sendyDispatcher(Application $app, array $sending): SendyDispatcher
    {
        // Refuse a merge field map that is not Sendy field names by tag handle
        $fields = $sending['sendy_merge_fields'] ?? [];
        if (! is_array($fields) || array_filter($fields, static fn (mixed $field, mixed $handle): bool => ! is_string($handle) || ! is_string($field) || trim($field) === '', ARRAY_FILTER_USE_BOTH) !== []) {
            throw new InvalidArgumentException('The `aether-email-builder.sending.sendy_merge_fields` config maps a merge tag handle to the Sendy field it reads.');
        }

        // Refuse a timezone PHP does not know
        $timezone = $sending['sendy_timezone'] ?? 'UTC';
        if (! is_string($timezone) || ! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('The `aether-email-builder.sending.sendy_timezone` config must be a timezone, such as America/Chicago.');
        }

        /** @var array<string, string> $fields */
        $settings = $app->make(SignupSettings::class);

        return new SendyDispatcher($app->make(Factory::class), (string) $settings->sendyUrl, (string) $settings->apiKey, $app->make(MergeTagRegistry::class), $fields, $timezone);
    }

    /**
     * Register the templates the site lists in its config.
     *
     * @param  EmailTemplateRegistry  $templates  The template registry.
     * @param  mixed  $configured  The `aether-email-builder.templates` config value.
     *
     * @throws InvalidArgumentException When the list or an entry is not shaped as the config file describes.
     */
    private function registerConfiguredTemplates(EmailTemplateRegistry $templates, mixed $configured): void
    {
        // Refuse a value that is not a list of templates
        if (! is_array($configured)) {
            throw new InvalidArgumentException('The `aether-email-builder.templates` config is a list of templates by handle.');
        }

        foreach ($configured as $handle => $template) {
            // Refuse an entry missing a part the config file names
            if (! is_string($handle) || ! is_array($template) || ! is_string($template['label'] ?? null) || ! is_string($template['layout'] ?? null) || ! is_array($template['sets'] ?? null)) {
                throw new InvalidArgumentException("The email template '{$handle}' in `aether-email-builder.templates` needs a `label`, a `layout` and a list of `sets`.");
            }

            $profile = $template['profile'] ?? 'default';
            $templates->register($handle, $template['label'], $template['layout'], $template['sets'], is_string($profile) ? $profile : 'default');
        }
    }
}
