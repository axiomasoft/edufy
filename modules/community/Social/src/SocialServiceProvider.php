<?php

declare(strict_types=1);

namespace Social;

use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\ServiceProvider;
use Social\Application\Ports\Identity\AccountFacts;
use Social\Application\Ports\Identity\ConsentHistory;
use Social\Application\Ports\Identity\ConsentService;
use Social\Application\Ports\Identity\ParentRelationshipReader;
use Social\Application\Ports\Identity\PrivacyReviewAuthority;
use Social\Application\Ports\Identity\StudentAgeReader;
use Social\Application\Ports\Notifications\CategoryRegistry;
use Social\Application\Ports\Platform\LifecycleSchoolDirectory;
use Social\Application\Ports\Platform\SettingsPort;
use Social\Application\Ports\Platform\TombstoneRetention;
use Social\Application\Ports\School\SchoolAudience;
use Social\Application\Ports\School\SchoolMembershipReader;
use Social\Domain\Models\Poll;
use Social\Domain\Models\PollVote;
use Social\Domain\Models\PostMeta;
use Social\Domain\Models\PostPromotion;
use Social\Infrastructure\Clients\School\HttpSchoolAudience;
use Social\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use Social\Infrastructure\Erasure\SocialErasureHandler;
use Social\Infrastructure\Lifecycle\PollRetentionPolicy;
use Social\Infrastructure\Lifecycle\PollVoteRetentionPolicy;
use Social\Infrastructure\Lifecycle\PostMetaRetentionPolicy;
use Social\Infrastructure\Lifecycle\PostPromotionRetentionPolicy;
use Social\Infrastructure\SocialServiceBindings;
use Social\Infrastructure\Tenancy\SocialTenantSqlExemption;
use Social\Infrastructure\Unavailable\IdentityAccountFacts;
use Social\Infrastructure\Unavailable\IdentityConsentHistory;
use Social\Infrastructure\Unavailable\IdentityConsentService;
use Social\Infrastructure\Unavailable\IdentityParentRelationshipReader;
use Social\Infrastructure\Unavailable\IdentityPrivacyReviewAuthority;
use Social\Infrastructure\Unavailable\IdentityStudentAgeReader;
use Social\Infrastructure\Unavailable\NotificationsCategoryRegistry;
use Social\Infrastructure\Unavailable\PlatformLifecycleSchoolDirectory;
use Social\Infrastructure\Unavailable\PlatformSettingsPort;
use Social\Infrastructure\Unavailable\PlatformTombstoneRetention;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class SocialServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $modulePath = dirname(__DIR__);
        $this->mergeConfigFrom(path: $modulePath.'/config/social.php', key: 'social');

        SocialServiceBindings::register(app: $this->app);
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

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(ConsentService::class, IdentityConsentService::class);
        $this->app->bind(ConsentHistory::class, IdentityConsentHistory::class);
        $this->app->bind(PrivacyReviewAuthority::class, IdentityPrivacyReviewAuthority::class);
        $this->app->bind(SettingsPort::class, PlatformSettingsPort::class);
        $this->app->bind(SchoolMembershipReader::class, fn (): SchoolMembershipReader => new HttpSchoolMembershipReader($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(StudentAgeReader::class, IdentityStudentAgeReader::class);
        $this->app->bind(ParentRelationshipReader::class, IdentityParentRelationshipReader::class);
        $this->app->bind(LifecycleSchoolDirectory::class, PlatformLifecycleSchoolDirectory::class);
        $this->app->bind(CategoryRegistry::class, NotificationsCategoryRegistry::class);
        $this->app->bind(TombstoneRetention::class, PlatformTombstoneRetention::class);
        $this->app->bind(SchoolAudience::class, fn (): SchoolAudience => new HttpSchoolAudience($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(AccountFacts::class, IdentityAccountFacts::class);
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
