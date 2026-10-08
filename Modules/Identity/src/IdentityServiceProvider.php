<?php

namespace Identity;

use AzGuard\Contracts\PermissionLayer;
use AzGuard\Registry\Contracts\PermissionCatalog;
use Identity\Application\Authorization\ExplicitSchoolContextResolver;
use Identity\Application\Bootstrap\AuthorizeSchoolCreation;
use Identity\Application\Bootstrap\EnsureBootstrapAdmin;
use Identity\Application\Consents\AppendOnlyConsentService;
use Identity\Application\Consents\ConsentHistoryReader;
use Identity\Application\Consents\ParentOrEligibleStudentConsentAuthorizer;
use Identity\Application\Consents\PrivacyReviewAuthorizer;
use Identity\Application\Onboarding\SettingsSchoolOnboardingService;
use Identity\Contracts\AccountReader;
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
use Identity\Infrastructure\Authorization\MembershipPermissionLayer;
use Identity\Infrastructure\Authorization\MembershipPermissionReader;
use Identity\Infrastructure\Erasure\IdentityErasureHandler;
use Identity\Infrastructure\StudentAgeReader as EloquentStudentAgeReader;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\AccountRetentionClock;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\SettingsScopeRegistrar;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Contracts\CanonicalAccountResolver::class, Infrastructure\CanonicalAccountReader::class);
        $this->app->scoped(ConsentHistory::class, ConsentHistoryReader::class);
        $this->app->scoped(PrivacyReviewAuthority::class, PrivacyReviewAuthorizer::class);
        $this->app->scoped(AccountRetentionClock::class, AccountRetentionClockReader::class);
        $this->app->bind(abstract: ParentRelationshipReader::class, concrete: Infrastructure\ParentRelationshipReader::class);
        $this->app->bind(abstract: AccountReader::class, concrete: AccountEloquentReader::class);
        $this->app->bind(Contracts\PlatformAdministratorDirectory::class, AccountEloquentReader::class);
        $this->app->bind(abstract: BootstrapAdmin::class, concrete: EnsureBootstrapAdmin::class);
        $this->app->bind(abstract: SchoolCreationAuthorizer::class, concrete: AuthorizeSchoolCreation::class);
        $this->app->bind(abstract: StudentAgeReader::class, concrete: EloquentStudentAgeReader::class);
        $this->app->scoped(abstract: ConsentWriteAuthorizer::class, concrete: ParentOrEligibleStudentConsentAuthorizer::class);
        $this->app->scoped(abstract: ConsentService::class, concrete: AppendOnlyConsentService::class);
        $this->app->scoped(abstract: SchoolContextResolver::class, concrete: ExplicitSchoolContextResolver::class);
        $this->app->scoped(abstract: SchoolOnboardingService::class, concrete: SettingsSchoolOnboardingService::class);
        $this->app->scoped(abstract: SchoolPermissionReader::class, concrete: MembershipPermissionReader::class);
        $this->app->scoped(abstract: PermissionLayer::class, concrete: MembershipPermissionLayer::class);
    }

    public function boot(): void
    {
        // Панельные providers регистрируются пакетом AzGuard во время boot. К этому
        // моменту каталог мог быть лениво резолвлен без их builders; пересобираем
        // его после завершения boot всех providers, до обработки первого запроса.
        $this->app->booted(function (): void {
            $this->app->forgetInstance(PermissionCatalog::class);
        });

        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'identity', handler: IdentityErasureHandler::class, models: [AuthSession::class, PasswordResetToken::class, User::class, Consent::class, ParentLink::class], retentionBasis: 'DP-08 §2.3: каркас учётной записи и доказательства явной заявки на удаление.');

        $this->app->make(SettingsScopeRegistrar::class)->registerScope(level: 'user', authorize: function (?string $id, ?string $schoolId, bool $platform): bool {
            return $id !== null && User::query()->whereKey($id)->exists()
                && ($platform || ($schoolId !== null && in_array($schoolId, $this->app->make(SchoolMembershipReader::class)->schoolIds(userId: $id), true)));
        });
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
