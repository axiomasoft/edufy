<?php

declare(strict_types=1);

namespace Social;

use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\InMemoryIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\ServiceProvider;
use Social\Application\Ports\Identity\AccountFacts;
use Social\Application\Ports\Identity\ConsentHistory;
use Social\Application\Ports\Identity\ConsentService;
use Social\Application\Ports\Identity\ParentRelationshipReader;
use Social\Application\Ports\Identity\PrivacyReviewAuthority;
use Social\Application\Ports\Identity\StudentAgeReader;
use Social\Application\Ports\Platform\LifecycleSchoolDirectory;
use Social\Application\Ports\Platform\SettingsPort;
use Social\Application\Ports\Platform\TombstoneRetention;
use Social\Application\Ports\School\SchoolAudience;
use Social\Application\Ports\School\SchoolMembershipReader;
use Social\Contracts\NewsFeed;
use Social\Domain\Models\Poll;
use Social\Domain\Models\PollVote;
use Social\Domain\Models\PostMeta;
use Social\Domain\Models\PostPromotion;
use Social\Infrastructure\Clients\Identity\HttpAccountFacts;
use Social\Infrastructure\Clients\Identity\HttpConsentHistory;
use Social\Infrastructure\Clients\Identity\HttpConsentService;
use Social\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Social\Infrastructure\Clients\Identity\HttpPrivacyReviewAuthority;
use Social\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use Social\Infrastructure\Clients\Identity\IdentityPrincipals;
use Social\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use Social\Infrastructure\Clients\School\HttpSchoolAudience;
use Social\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use Social\Infrastructure\Erasure\SocialErasureHandler;
use Social\Infrastructure\Lifecycle\PollRetentionPolicy;
use Social\Infrastructure\Lifecycle\PollVoteRetentionPolicy;
use Social\Infrastructure\Lifecycle\PostMetaRetentionPolicy;
use Social\Infrastructure\Lifecycle\PostPromotionRetentionPolicy;
use Social\Infrastructure\PostMetaNewsFeed;
use Social\Infrastructure\Realtime\SocKitReverbFeedPublisher;
use Social\Infrastructure\Settings\PolicySnapshotSettings;
use Social\Infrastructure\SocialServiceBindings;
use Social\Infrastructure\SocKit;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Groups\Contracts\MembershipAdministration;
use SocKit\Groups\Contracts\MembershipConsent;
use SocKit\Modules\Contracts\Module;
use SocKit\Modules\ModuleManifest;
use SocKit\Modules\ModuleRegistrar;
use SocKit\Operations\Contracts\MissingReceiptPolicy;
use SocKit\Operations\Contracts\MutationAuthorityFence;
use SocKit\Posts\Contracts\ContentSafety;
use SocKit\Posts\Contracts\MediaResolver;
use Social\Infrastructure\Tenancy\SocialTenantSqlExemption;
use Social\Infrastructure\Unavailable\PlatformTombstoneRetention;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class SocialServiceProvider extends ServiceProvider
{
    /** Other community modules contribute their handlers to this owner registry. */
    public const string WIRE_HANDLERS = 'community.wire.handlers';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/lifecycle-school-directory.php', 'social.lifecycle_school_directory');
        $this->registerUnavailableAdapters();
        $this->registerWire();
        $modulePath = dirname(__DIR__);
        $this->mergeConfigFrom(path: $modulePath.'/config/social.php', key: 'social');

        $this->registerSocKit();
        $this->registerReverb();
        SocialServiceBindings::register(app: $this->app);
        $this->app->scoped(NewsFeed::class, PostMetaNewsFeed::class);
    }

    private function registerReverb(): void
    {
        $this->callAfterResolving(BroadcastManager::class, static function (BroadcastManager $broadcasts): void {
            $broadcasts->extend('reverb', static fn ($app, array $config) => new class($broadcasts->pusher($config), $config['jsonp'] ?? false) extends PusherBroadcaster
            {
                public function broadcast(array $channels, $event, array $payload = []): void
                {
                    $names = $this->formatChannels($channels);
                    if (! array_any($names, static fn (string $name): bool => str_contains($name, ':') || str_contains($name, '~'))) {
                        parent::broadcast($channels, $event, $payload);

                        return;
                    }

                    // Reverb accepts the names signed by authorize_channel. The Pusher SDK's
                    // hosted-service trigger validator rejects Chatom's colon and escape segments.
                    $socket = $payload['socket'] ?? null;
                    unset($payload['socket']);
                    $data = json_encode($payload, JSON_THROW_ON_ERROR);
                    foreach (array_chunk($names, 100) as $batch) {
                        $this->getPusher()->post('/events', json_encode([
                            'name' => $event, 'channels' => $batch, 'data' => $data,
                            ...($socket === null ? [] : ['socket_id' => $socket]),
                        ], JSON_THROW_ON_ERROR));
                    }
                }
            });
        });
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new SocialTenantSqlExemption);
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(self::class, 'soc_post_meta');
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }
        $this->loadRoutesFrom($modulePath.'/routes/internal.php');

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $registry = $this->app->make(LifecycleRegistrar::class);
        $registry->register(model: PostMeta::class, policy: PostMetaRetentionPolicy::class);
        $registry->register(model: PostPromotion::class, policy: PostPromotionRetentionPolicy::class);
        $registry->register(model: Poll::class, policy: PollRetentionPolicy::class);
        $registry->register(model: PollVote::class, policy: PollVoteRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'soc_host',
            handler: SocialErasureHandler::class,
            models: [PostMeta::class, PostPromotion::class, Poll::class, PollVote::class],
        );
    }

    private function registerSocKit(): void
    {
        config(['database.connections.community' => [...config('database.connections.pgsql'), 'search_path' => 'community']]);
        $this->app->scoped(SocKit\EdufySocKitActorResolver::class);
        $this->app->scoped(SocKit\EdufySocialActorPolicyReader::class, SocKit\SchoolActorPolicyReader::class);
        $this->app->scoped(SocKit\EdufySocKitRoleAuthorizer::class);
        $this->app->scoped(ActionAuthorizer::class, SocKit\TariffGatedActionAuthorizer::class);
        $this->app->bind(\SocKit\Posts\Internal\PostsModule::class, static fn () => new class implements Module
        {
            public function manifest(): ModuleManifest
            {
                return (new SocKit\EdufyPostsModule)->manifest();
            }

            public function register(ModuleRegistrar $registrar): void
            {
                (new SocKit\EdufyPostsModule)->register($registrar);
                $registrar->outboxConsumer('edufy.reverb', SocKitReverbFeedPublisher::class);
            }
        });
        $this->app->scoped(MutationAuthorityFence::class, SocKit\EdufySocKitMutationFence::class);
        $this->app->scoped(MissingReceiptPolicy::class, SocKit\EdufySocKitMissingReceiptPolicy::class);
        $this->app->scoped(MembershipAdministration::class, SocKit\EdufySocKitMembershipAdmin::class);
        $this->app->scoped(MembershipConsent::class, SocKit\EdufySocKitMembershipConsent::class);
        $this->app->scoped(ContentSafety::class, SocKit\EdufySocKitContentSafety::class);
        $this->app->scoped(MediaResolver::class, SocKit\EdufySocKitMediaResolver::class);
        $this->app->when(SocKit\EdufySocKitMediaResolver::class)->needs(WireClient::class)->give(fn () => $this->ownerClient('files'));
        $this->app->when(SocKit\EdufySocKitContentSafety::class)->needs(WireClient::class)->give(fn () => $this->ownerClient('moderation'));
        $this->app->when(SocKit\EdufySocKitGroupMembership::class)->needs(WireClient::class)->give(fn () => $this->schoolClient());
        $this->app->bind(SocKit\EdufyRelayHandles::BINDING, fn ($app, array $params) => $app->make(SocKit\EdufyRelayHandles::class)->forPanel($params['panel']));
        $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, static function ($schedule): void {
            $schedule->command('sockit:relay --panel=edufy.social --once')->everyMinute()->withoutOverlapping();
        });
    }

    private function ownerClient(string $owner): WireClient
    {
        $prefix = 'COMMUNITY_'.strtoupper($owner);
        $url = getenv($prefix.'_URL');
        $secret = getenv($prefix.'_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            throw new CapabilityUnavailable('community.'.$owner, $owner, 'wire_endpoint_unconfigured');
        }
        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('community', $owner, $url, $secret, ! $this->app->environment('production')));
    }

    private function registerWire(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/wire.php', 'community.wire');
        $this->app->singleton(self::WIRE_HANDLERS, function (): HandlerRegistry {
            $handlers = new HandlerRegistry(new ContractCatalog($this->contractsDir()), 'community');
            $handlers->bind('community.public_posts.read', fn ($request) => $this->app->make(Presentation\Internal\PublicPostsHandlers::class)->read($request));

            return $handlers;
        });
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $entries = config('community.wire.credentials');

            return new WireKernel(
                catalog: new ContractCatalog($this->contractsDir()),
                owner: 'community',
                credentials: new CredentialStore('community', is_array($entries) ? $entries : [], $this->app->environment('production')),
                handlers: $this->app->make(self::WIRE_HANDLERS),
                // Only queries are served here; they never read or write replay records.
                registry: new InMemoryIdempotencyRegistry,
            );
        });
    }

    /** Dedicated ACK read credential; no inventory or deletion authority. */
    private function acknowledgedSchoolDirectory(): HttpAcknowledgedLifecycleSchoolDirectory
    {
        $capability = 'community.platform.lifecycle_school_directory.read';
        $url = config('social.lifecycle_school_directory.url');
        $parts = is_string($url) ? parse_url($url) : false;
        $credential = config('social.lifecycle_school_directory.credential');
        $secret = is_array($credential) ? ($credential['secret'] ?? null) : null;
        if (config('social.lifecycle_school_directory.enabled') !== true
            || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || ! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url) !== 0
            || ! is_string($secret) || preg_match('/\A[A-Za-z0-9._~+\/-]{32,}={0,2}\z/', $secret) !== 1
            || $secret === getenv('COMMUNITY_PLATFORM_CREDENTIAL')
            || ($credential['caller'] ?? null) !== 'community' || ($credential['owner'] ?? null) !== 'platform'
            || ($credential['operations'] ?? null) !== ['platform.lifecycle_school_directory.read']) {
            throw new CapabilityUnavailable($capability, 'community', 'ack_directory_configuration_incomplete');
        }
        ServiceCatalog::requireCapability($capability, 'community');
        if ((ServiceCatalog::read('capabilities.json')['capabilities'][$capability]['owner'] ?? null) !== 'community') {
            throw new CapabilityUnavailable($capability, 'community', 'ack_directory_approval_owner_mismatch');
        }

        return new HttpAcknowledgedLifecycleSchoolDirectory($this->app->makeWith(WireClient::class, [
            'catalog' => new ContractCatalog($this->contractsDir()),
            'endpoint' => new OwnerEndpoint('community', 'platform', $url, $secret, testing: $this->app->environment('local', 'testing')),
        ]), static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose,
        ]));
    }

    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(ConsentService::class, HttpConsentService::class);
        $this->app->bind(ConsentHistory::class, HttpConsentHistory::class);
        $this->app->bind(PrivacyReviewAuthority::class, HttpPrivacyReviewAuthority::class);
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(SchoolMembershipReader::class, fn (): SchoolMembershipReader => new HttpSchoolMembershipReader($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(StudentAgeReader::class, HttpStudentAgeReader::class);
        $this->app->bind(ParentRelationshipReader::class, fn (): ParentRelationshipReader => new HttpParentRelationshipReader($this->identityClient(), static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose])));
        $this->app->scoped(IdentityPrincipals::class, fn (): IdentityPrincipals => new IdentityPrincipals($this->identityClient()));
        $this->app->bind(LifecycleSchoolDirectory::class, fn (): LifecycleSchoolDirectory => $this->acknowledgedSchoolDirectory());
        $this->app->bind(TombstoneRetention::class, PlatformTombstoneRetention::class);
        $this->app->bind(SchoolAudience::class, fn (): SchoolAudience => new HttpSchoolAudience($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(AccountFacts::class, HttpAccountFacts::class);
        $this->app->bindIf(Contracts\Qualification\SocKitFoundationQualificationPort::class, SocKit\SocKitQualification::class);
        $this->app->bindIf(Contracts\Qualification\SocialPrivacyCascadePort::class, SocKit\SocKitQualification::class);
        $this->app->scoped(Application\Qualification\QualifySocialFoundationConformance::class, Application\Qualification\QualifySocialFoundationConformance::class);
        $this->app->scoped(Application\Qualification\ExecuteSocialPrivacyCascade::class, Application\Qualification\ExecuteSocialPrivacyCascade::class);
    }

    /** wire client of the school owner (COMMUNITY_SCHOOL_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function schoolClient(): WireClient
    {
        $secret = getenv('COMMUNITY_SCHOOL_CREDENTIAL');
        $url = getenv('COMMUNITY_SCHOOL_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('community.school', 'school', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('s', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('community', 'school', $url, $secret, $testing));
    }

    private function identityClient(): WireClient
    {
        $secret = getenv('COMMUNITY_IDENTITY_CREDENTIAL');
        $url = getenv('COMMUNITY_IDENTITY_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('community.identity', 'identity', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('i', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('community', 'identity', $url, $secret, $testing));
    }

    /** @return \Closure(string, ?string): CallContext school scope of the given school, else of the current tenant school */
    private function schoolContext(): \Closure
    {
        return function (string $purpose, ?string $schoolId): CallContext {
            $schoolId ??= $this->app->make(TenantContext::class)->key()->storedId();
            if (! is_string($schoolId)) {
                throw new CapabilityUnavailable('community.school.'.$purpose, 'school', 'school_scope_required');
            }

            return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose]);
        };
    }

    private function contractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 4).'/contracts';
    }
}
