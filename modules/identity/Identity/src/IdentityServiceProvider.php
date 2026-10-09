<?php

declare(strict_types=1);

namespace Identity;

use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Identity\Application\Authorization\ExplicitSchoolContextResolver;
use Identity\Application\Bootstrap\AuthorizeSchoolCreation;
use Identity\Application\Bootstrap\EnsureBootstrapAdmin;
use Identity\Application\Consents\AppendOnlyConsentService;
use Identity\Application\Consents\ConsentHistoryReader;
use Identity\Application\Consents\ParentOrEligibleStudentConsentAuthorizer;
use Identity\Application\Consents\PrivacyReviewAuthorizer;
use Identity\Application\Onboarding\SettingsSchoolOnboardingService;
use Identity\Application\Ports\Platform\SettingsPort;
use Identity\Contracts\AccountReader;
use Identity\Contracts\AccountRetentionClock;
use Identity\Contracts\BootstrapAdmin;
use Identity\Contracts\ConsentHistory;
use Identity\Contracts\ConsentService;
use Identity\Contracts\ConsentWriteAuthorizer;
use Identity\Contracts\ParentRelationshipReader;
use Identity\Contracts\PrivacyReviewAuthority;
use Identity\Contracts\SchoolContextResolver;
use Identity\Contracts\SchoolCreationAuthorizer;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Contracts\SchoolOnboardingService;
use Identity\Contracts\SchoolPermissionReader;
use Identity\Contracts\StudentAgeReader;
use Identity\Domain\Models\AuthSession;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\PasswordResetToken;
use Identity\Domain\Models\User;
use Identity\Infrastructure\AccountEloquentReader;
use Identity\Infrastructure\AccountRetentionClockReader;
use Identity\Infrastructure\Composition\UnavailableSchoolMembershipReader;
use Identity\Infrastructure\Composition\UnavailableSchoolPermissionReader;
use Identity\Infrastructure\Erasure\IdentityErasureHandler;
use Identity\Infrastructure\StudentAgeReader as EloquentStudentAgeReader;
use Identity\Infrastructure\Unavailable\PlatformSettingsPort;
use Illuminate\Support\ServiceProvider;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $this->mergeConfigFrom(dirname(__DIR__).'/config/auth.php', 'auth');
        $this->app->bind(Contracts\CanonicalAccountResolver::class, Infrastructure\CanonicalAccountReader::class);
        $this->app->scoped(ConsentHistory::class, ConsentHistoryReader::class);
        $this->app->scoped(PrivacyReviewAuthority::class, function (): PrivacyReviewAuthority {
            ServiceCatalog::requireCapability('identity.privacy_review');

            return $this->app->build(PrivacyReviewAuthorizer::class);
        });
        $this->app->scoped(AccountRetentionClock::class, AccountRetentionClockReader::class);
        $this->app->bind(abstract: ParentRelationshipReader::class, concrete: Infrastructure\ParentRelationshipReader::class);
        $this->app->bind(abstract: AccountReader::class, concrete: AccountEloquentReader::class);
        $this->app->bind(Contracts\PlatformAdministratorDirectory::class, AccountEloquentReader::class);
        $this->app->bind(abstract: BootstrapAdmin::class, concrete: EnsureBootstrapAdmin::class);
        $this->app->bind(SchoolCreationAuthorizer::class, function (): SchoolCreationAuthorizer {
            ServiceCatalog::requireCapability('identity.school_creation');

            return $this->app->build(AuthorizeSchoolCreation::class);
        });
        $this->app->bind(abstract: StudentAgeReader::class, concrete: EloquentStudentAgeReader::class);
        $this->app->scoped(abstract: ConsentWriteAuthorizer::class, concrete: ParentOrEligibleStudentConsentAuthorizer::class);
        $this->app->scoped(abstract: ConsentService::class, concrete: AppendOnlyConsentService::class);
        $this->app->scoped(AppendOnlyConsentService::class, function (): AppendOnlyConsentService {
            // Keep consent reads independent even when an AuditPort binding exists.
            return new AppendOnlyConsentService(
                authorizer: $this->app->make(ConsentWriteAuthorizer::class),
                tenant: $this->app->make(TenantContext::class),
                history: $this->app->make(ConsentHistory::class),
            );
        });
        $this->app->scoped(SchoolContextResolver::class, function (): SchoolContextResolver {
            ServiceCatalog::requireCapability('identity.school_context');

            return $this->app->build(ExplicitSchoolContextResolver::class);
        });
        $this->app->scoped(SchoolOnboardingService::class, function (): SchoolOnboardingService {
            ServiceCatalog::requireCapability('identity.school_onboarding');

            return $this->app->build(SettingsSchoolOnboardingService::class);
        });
        $this->app->scoped(abstract: SchoolPermissionReader::class, concrete: UnavailableSchoolPermissionReader::class);
        $this->app->scoped(abstract: Application\Ports\Authorization\AuthorizationEngine::class, concrete: Infrastructure\Unavailable\AzGuardAuthorizationEngine::class);
        $this->app->scoped(SchoolMembershipReader::class, UnavailableSchoolMembershipReader::class);

        // Exact concrete admission also covers direct and nested container resolution.
        $this->app->bind(ExplicitSchoolContextResolver::class, function (): ExplicitSchoolContextResolver {
            ServiceCatalog::requireCapability('identity.school_context');

            return $this->app->build(ExplicitSchoolContextResolver::class);
        });
        $this->app->beforeResolving(ExplicitSchoolContextResolver::class, function (): void {
            ServiceCatalog::requireCapability('identity.school_context');
        });
        $this->app->bind(SettingsSchoolOnboardingService::class, function (): SettingsSchoolOnboardingService {
            ServiceCatalog::requireCapability('identity.school_onboarding');

            return $this->app->build(SettingsSchoolOnboardingService::class);
        });
        $this->app->beforeResolving(SettingsSchoolOnboardingService::class, function (): void {
            ServiceCatalog::requireCapability('identity.school_onboarding');
        });
        $this->app->bind(PrivacyReviewAuthorizer::class, function (): PrivacyReviewAuthorizer {
            ServiceCatalog::requireCapability('identity.privacy_review');

            return $this->app->build(PrivacyReviewAuthorizer::class);
        });
        $this->app->beforeResolving(PrivacyReviewAuthorizer::class, function (): void {
            ServiceCatalog::requireCapability('identity.privacy_review');
        });
        $this->app->bind(AuthorizeSchoolCreation::class, function (): AuthorizeSchoolCreation {
            ServiceCatalog::requireCapability('identity.school_creation');

            return $this->app->build(AuthorizeSchoolCreation::class);
        });
        $this->app->beforeResolving(AuthorizeSchoolCreation::class, function (): void {
            ServiceCatalog::requireCapability('identity.school_creation');
        });
        $this->app->bind(Application\Users\MergeDuplicateAccounts::class, function (): Application\Users\MergeDuplicateAccounts {
            ServiceCatalog::requireCapability('identity.account_merge');

            return $this->app->build(Application\Users\MergeDuplicateAccounts::class);
        });
        $this->app->beforeResolving(Application\Users\MergeDuplicateAccounts::class, function (): void {
            ServiceCatalog::requireCapability('identity.account_merge');
        });
        $this->app->bind(Application\Authorization\AuditedContingentRead::class, function (): Application\Authorization\AuditedContingentRead {
            ServiceCatalog::requireCapability('identity.audited_school_read');

            return $this->app->build(Application\Authorization\AuditedContingentRead::class);
        });
        $this->app->beforeResolving(Application\Authorization\AuditedContingentRead::class, function (): void {
            ServiceCatalog::requireCapability('identity.audited_school_read');
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Presentation\Console\FirstAdminCommand::class]);
        }

        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'identity', handler: IdentityErasureHandler::class, models: [AuthSession::class, PasswordResetToken::class, User::class, Consent::class, ParentLink::class], retentionBasis: 'DP-08 §2.3: каркас учётной записи и доказательства явной заявки на удаление.');

        $this->app->make(SettingsScopeRegistrar::class)->registerScope(level: 'user', authorize: function (?string $id, ?string $schoolId, bool $platform): bool {
            if ($id === null || (! $platform && $schoolId === null)) {
                return false;
            }
            if (! $platform && $schoolId !== null) {
                // Admission precedes the local query as well as foreign membership resolution.
                ServiceCatalog::requireCapability('identity.school_memberships');
            }

            return User::query()->whereKey($id)->exists()
                && ($platform || ($schoolId !== null && in_array($schoolId, $this->app->make(SchoolMembershipReader::class)->schoolIds(userId: $id), true)));
        });
        $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');
    }

    /** A2.4: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(SettingsPort::class, PlatformSettingsPort::class);
    }
}
