<?php

declare(strict_types=1);

namespace Identity;

use App\Runtime\CompositionManifest;
use App\Runtime\RuntimeSelection;
use AzGuard\Contracts\PermissionLayer;
use AzGuard\Registry\Contracts\PermissionCatalog;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Identity\Application\Authorization\ExplicitSchoolContextResolver;
use Identity\Application\Bootstrap\AuthorizeSchoolCreation;
use Identity\Application\Bootstrap\EnsureBootstrapAdmin;
use Identity\Application\Consents\AppendOnlyConsentService;
use Identity\Application\Consents\ConsentHistoryReader;
use Identity\Application\Consents\ParentOrEligibleStudentConsentAuthorizer;
use Identity\Application\Consents\PrivacyReviewAuthorizer;
use Identity\Application\Onboarding\SettingsSchoolOnboardingService;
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
use Identity\Infrastructure\Authorization\IdentityPermissionLayer;
use Identity\Infrastructure\Composition\UnavailableSchoolMembershipReader;
use Identity\Infrastructure\Composition\UnavailableSchoolPermissionReader;
use Identity\Infrastructure\Erasure\IdentityErasureHandler;
use Identity\Infrastructure\StudentAgeReader as EloquentStudentAgeReader;
use Illuminate\Support\ServiceProvider;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/auth.php', 'auth');
        $this->mergeConfigFrom(dirname(__DIR__).'/config/az-guard.php', 'az-guard');
        $this->app->bind(Contracts\CanonicalAccountResolver::class, Infrastructure\CanonicalAccountReader::class);
        $this->app->scoped(ConsentHistory::class, ConsentHistoryReader::class);
        $this->app->scoped(PrivacyReviewAuthority::class, function (): PrivacyReviewAuthority {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.privacy_review');

            return $this->app->build(PrivacyReviewAuthorizer::class);
        });
        $this->app->scoped(AccountRetentionClock::class, AccountRetentionClockReader::class);
        $this->app->bind(abstract: ParentRelationshipReader::class, concrete: Infrastructure\ParentRelationshipReader::class);
        $this->app->bind(abstract: AccountReader::class, concrete: AccountEloquentReader::class);
        $this->app->bind(Contracts\PlatformAdministratorDirectory::class, AccountEloquentReader::class);
        $this->app->bind(abstract: BootstrapAdmin::class, concrete: EnsureBootstrapAdmin::class);
        $this->app->bind(SchoolCreationAuthorizer::class, function (): SchoolCreationAuthorizer {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.school_creation');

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
            $this->app->make(CompositionManifest::class)->requireCapability('identity.school_context');

            return $this->app->build(ExplicitSchoolContextResolver::class);
        });
        $this->app->scoped(SchoolOnboardingService::class, function (): SchoolOnboardingService {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.school_onboarding');

            return $this->app->build(SettingsSchoolOnboardingService::class);
        });
        $this->app->scoped(abstract: SchoolPermissionReader::class, concrete: UnavailableSchoolPermissionReader::class);
        $this->app->scoped(abstract: PermissionLayer::class, concrete: IdentityPermissionLayer::class);
        $this->app->scoped(SchoolMembershipReader::class, UnavailableSchoolMembershipReader::class);

        // Exact concrete admission also covers direct and nested container resolution.
        $this->app->bind(ExplicitSchoolContextResolver::class, function (): ExplicitSchoolContextResolver {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.school_context');

            return $this->app->build(ExplicitSchoolContextResolver::class);
        });
        $this->app->beforeResolving(ExplicitSchoolContextResolver::class, function (): void {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.school_context');
        });
        $this->app->bind(SettingsSchoolOnboardingService::class, function (): SettingsSchoolOnboardingService {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.school_onboarding');

            return $this->app->build(SettingsSchoolOnboardingService::class);
        });
        $this->app->beforeResolving(SettingsSchoolOnboardingService::class, function (): void {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.school_onboarding');
        });
        $this->app->bind(PrivacyReviewAuthorizer::class, function (): PrivacyReviewAuthorizer {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.privacy_review');

            return $this->app->build(PrivacyReviewAuthorizer::class);
        });
        $this->app->beforeResolving(PrivacyReviewAuthorizer::class, function (): void {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.privacy_review');
        });
        $this->app->bind(AuthorizeSchoolCreation::class, function (): AuthorizeSchoolCreation {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.school_creation');

            return $this->app->build(AuthorizeSchoolCreation::class);
        });
        $this->app->beforeResolving(AuthorizeSchoolCreation::class, function (): void {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.school_creation');
        });
        $this->app->bind(Application\Users\MergeDuplicateAccounts::class, function (): Application\Users\MergeDuplicateAccounts {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.account_merge');

            return $this->app->build(Application\Users\MergeDuplicateAccounts::class);
        });
        $this->app->beforeResolving(Application\Users\MergeDuplicateAccounts::class, function (): void {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.account_merge');
        });
        $this->app->bind(Application\Authorization\AuditedContingentRead::class, function (): Application\Authorization\AuditedContingentRead {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.audited_school_read');

            return $this->app->build(Application\Authorization\AuditedContingentRead::class);
        });
        $this->app->beforeResolving(Application\Authorization\AuditedContingentRead::class, function (): void {
            $this->app->make(CompositionManifest::class)->requireCapability('identity.audited_school_read');
        });
    }

    public function boot(): void
    {
        // The context package registers its default layer after owner register().
        $this->app->forgetInstance(PermissionLayer::class);
        $this->app->scoped(PermissionLayer::class, IdentityPermissionLayer::class);
        // Панельные providers регистрируются пакетом AzGuard во время boot. К этому
        // моменту каталог мог быть лениво резолвлен без их builders; пересобираем
        // его после завершения boot всех providers, до обработки первого запроса.
        $this->app->booted(function (): void {
            $this->app->forgetInstance(PermissionCatalog::class);
        });

        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'identity', handler: IdentityErasureHandler::class, models: [AuthSession::class, PasswordResetToken::class, User::class, Consent::class, ParentLink::class], retentionBasis: 'DP-08 §2.3: каркас учётной записи и доказательства явной заявки на удаление.');

        $this->app->make(SettingsScopeRegistrar::class)->registerScope(level: 'user', authorize: function (?string $id, ?string $schoolId, bool $platform): bool {
            if ($id === null || (! $platform && $schoolId === null)) {
                return false;
            }
            if (! $platform && $schoolId !== null) {
                // Admission precedes the local query as well as foreign membership resolution.
                $this->app->make(CompositionManifest::class)->requireCapability('identity.school_memberships');
            }

            return User::query()->whereKey($id)->exists()
                && ($platform || ($schoolId !== null && in_array($schoolId, $this->app->make(SchoolMembershipReader::class)->schoolIds(userId: $id), true)));
        });
        if ($this->app->make(RuntimeSelection::class)->isProcess('console')) {
            $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');
        }
    }
}
