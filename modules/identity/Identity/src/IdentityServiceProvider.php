<?php

declare(strict_types=1);

namespace Identity;

use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\InMemoryIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Identity\Application\Authorization\ExplicitSchoolContextResolver;
use Identity\Application\Bootstrap\AuthorizeSchoolCreation;
use Identity\Application\Bootstrap\EnsureBootstrapAdmin;
use Identity\Application\Consents\AppendOnlyConsentService;
use Identity\Application\Consents\ConsentHistoryReader;
use Identity\Application\Consents\ParentOrEligibleStudentConsentAuthorizer;
use Identity\Application\Consents\PrivacyReviewAuthorizer;
use Identity\Application\Onboarding\SettingsSchoolOnboardingService;
use Identity\Application\Ports\Platform\SettingsPort;
use Identity\Application\Sessions\IdentityAudience;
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
use Identity\Domain\Models\ActorCredential;
use Identity\Domain\Models\AuthSession;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\PasswordResetToken;
use Identity\Domain\Models\User;
use Identity\Infrastructure\AccountEloquentReader;
use Identity\Infrastructure\AccountRetentionClockReader;
use Identity\Infrastructure\Authorization\AzGuardAuthorizationEngine;
use Identity\Infrastructure\Authorization\IdentityAdminPanelProvider;
use Identity\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use Identity\Infrastructure\Clients\School\HttpSchoolPermissionReader;
use Identity\Infrastructure\Composition\UnavailablePlatformModerationReader;
use Identity\Infrastructure\Composition\UnavailableSchoolMembershipReader;
use Identity\Infrastructure\Composition\UnavailableSchoolPermissionReader;
use Identity\Infrastructure\Erasure\IdentityErasureHandler;
use Identity\Infrastructure\Principals\LocalPrincipalDirectory;
use Identity\Infrastructure\StudentAgeReader as EloquentStudentAgeReader;
use Identity\Infrastructure\Unavailable\PlatformSettingsPort;
use Identity\Presentation\Internal\AccountReaderHandlers;
use Identity\Presentation\Internal\ConsentReadHandlers;
use Identity\Presentation\Internal\ContactHandlers;
use Identity\Presentation\Internal\ParentRelationshipHandlers;
use Identity\Presentation\Internal\PrincipalHandlers;
use Identity\Presentation\Internal\SchoolMembershipHandlers;
use Identity\Presentation\Internal\StudentAgeHandlers;
use Illuminate\Support\ServiceProvider;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Application\ReviewerRelay\RelayReviewerApproval::class, fn () => new Application\ReviewerRelay\RelayReviewerApproval(
            $this->app->make(Application\Sessions\IdentitySessionGate::class),
            $this->app->make(Application\Principals\ExchangeActorCredential::class),
            fn () => $this->app->make(Application\Ports\Government\ReviewerAdmission::class),
        ));
        $this->app->bind(Application\Ports\Government\ReviewerAdmission::class,
            fn () => $this->app->make(Infrastructure\Clients\Government\ReviewerAdmissionClient::class));
        $this->app->bind(Infrastructure\Clients\Government\ReviewerAdmissionClient::class, function () {
            $url = getenv('IDENTITY_GOVERNMENT_URL');
            $secret = getenv('IDENTITY_GOVERNMENT_CREDENTIAL');
            if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                throw new WireException(ErrorCode::Unavailable);
            }

            return new Infrastructure\Clients\Government\ReviewerAdmissionClient(new ContractCatalog($this->contractsDir()),
                new OwnerEndpoint('identity', 'government', $url, $secret, $this->app->environment('testing')));
        });
        $this->registerUnavailableAdapters();
        $this->mergeConfigFrom(dirname(__DIR__).'/config/auth.php', 'auth');
        $this->app->register(IdentityAdminPanelProvider::class);
        $this->app->scoped(Application\Ports\Authorization\AuthorizationEngine::class, AzGuardAuthorizationEngine::class);
        $this->app->scoped(PrincipalDirectory::class, LocalPrincipalDirectory::class);
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $catalog = new ContractCatalog($this->contractsDir());
            $entries = config('identity.wire.credentials');
            $store = new CredentialStore('identity', is_array($entries) ? $entries : [], $this->app->environment('production'));
            $handlers = new HandlerRegistry($catalog, 'identity');
            $handlers->bind('identity.principals.exchange', function ($request) {
                $session = app()->bound('identity.wire.session') ? app('identity.wire.session') : ['id' => null, 'account_id' => null];

                return app(PrincipalHandlers::class)->exchange($request, $session['id'] ?? null, $session['account_id'] ?? null);
            });
            $handlers->bind('identity.principals.validate', fn ($request) => app(PrincipalHandlers::class)->validate($request));
            $handlers->bind('identity.contacts.resolve', fn ($request) => app(ContactHandlers::class)->resolve($request));
            $handlers->bind('identity.consent_service.current', fn ($request) => app(ConsentReadHandlers::class)->current($request));
            $handlers->bind('identity.consent_service.current_scoped', fn ($request) => app(ConsentReadHandlers::class)->currentScoped($request));
            $handlers->bind('identity.consent_service.is_granted', fn ($request) => app(ConsentReadHandlers::class)->isGranted($request));
            $handlers->bind('identity.consent_history.revocations', fn ($request) => app(ConsentReadHandlers::class)->revocations($request));
            $handlers->bind('identity.parent_relationship_reader.children_among', fn ($request) => app(ParentRelationshipHandlers::class)->childrenAmong($request));
            $handlers->bind('identity.parent_relationship_reader.parents_for_students', fn ($request) => app(ParentRelationshipHandlers::class)->parentsForStudents($request));
            $handlers->bind('identity.parent_relationship_reader.student_ids_for_parent', fn ($request) => app(ParentRelationshipHandlers::class)->studentIdsForParent($request));
            $handlers->bind('identity.parent_relationship_reader.links_parent_to_student', fn ($request) => app(ParentRelationshipHandlers::class)->linksParentToStudent($request));
            $handlers->bind('identity.student_age_reader.is_minor', fn ($request) => app(StudentAgeHandlers::class)->isMinor($request));
            $handlers->bind('identity.student_age_reader.age_band', fn ($request) => app(StudentAgeHandlers::class)->ageBand($request));
            $handlers->bind('identity.student_age_reader.age_years', fn ($request) => app(StudentAgeHandlers::class)->ageYears($request));
            $handlers->bind('identity.account_reader.exists', fn ($request) => app(AccountReaderHandlers::class)->exists($request));
            $handlers->bind('identity.account_reader.is_platform_administrator', fn ($request) => app(AccountReaderHandlers::class)->isPlatformAdministrator($request));
            $handlers->bind('identity.account_reader.notification_recipient_ids', fn ($request) => app(AccountReaderHandlers::class)->notificationRecipientIds($request));
            $handlers->bind('identity.platform_administrator_directory.administrator_ids', fn ($request) => app(AccountReaderHandlers::class)->administratorIds($request));
            $handlers->bind('identity.school_membership_reader.school_ids', fn ($request) => app(SchoolMembershipHandlers::class)->schoolIds($request));
            $handlers->bind('identity.school_membership_reader.in_school', fn ($request) => app(SchoolMembershipHandlers::class)->inSchool($request));
            $handlers->bind('identity.school_membership_reader.active_staff_user_ids', fn ($request) => app(SchoolMembershipHandlers::class)->activeStaffUserIds($request));
            $handlers->bind('identity.school_membership_reader.admin_director_staff_user_ids', fn ($request) => app(SchoolMembershipHandlers::class)->adminDirectorStaffUserIds($request));

            $handlers->bind('identity.school_permission_reader.role_for', fn ($request) => app(Presentation\Internal\SchoolPermissionHandlers::class)->roleFor($request));
            $handlers->bind('identity.school_permission_reader.actor_ids_for', fn ($request) => app(Presentation\Internal\SchoolPermissionHandlers::class)->actorIdsFor($request));
            $handlers->bind('identity.privacy_review_authority.authorize', fn ($request) => app(Presentation\Internal\PrivacyReviewHandlers::class)->authorize($request));

            $handlers->bind('identity.crisis_stakeholder_reader.recipient_user_ids', fn ($request) => app(Presentation\Internal\CrisisStakeholderHandlers::class)->recipientUserIds($request));

            return new WireKernel($catalog, 'identity', $store, $handlers, new InMemoryIdempotencyRegistry);
        });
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
        $this->app->scoped(Contracts\PlatformModerationReader::class, UnavailablePlatformModerationReader::class);
        $this->app->scoped(SchoolPermissionReader::class, function (): SchoolPermissionReader {
            $client = $this->schoolClient();

            return $client === null ? new UnavailableSchoolPermissionReader : new HttpSchoolPermissionReader($client, $this->app->make(TenantContext::class));
        });
        $this->app->scoped(SchoolMembershipReader::class, function (): SchoolMembershipReader {
            $client = $this->schoolClient();

            return $client === null ? new UnavailableSchoolMembershipReader : new HttpSchoolMembershipReader($client, $this->app->make(TenantContext::class));
        });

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
        config([
            'session.cookie' => IdentityAudience::COOKIE,
            'auth.providers.users.model' => User::class,
            'auth.principal_audience' => IdentityAudience::NAME,
        ]);
        $this->loadRoutesFrom(dirname(__DIR__).'/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([Presentation\Console\FirstAdminCommand::class]);
        }

        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'identity', handler: IdentityErasureHandler::class, models: [AuthSession::class, LoginSession::class, ActorCredential::class, PasswordResetToken::class, User::class, Consent::class, ParentLink::class], retentionBasis: 'DP-08 §2.3: каркас учётной записи и доказательства явной заявки на удаление.');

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

    private function schoolClient(): ?WireClient
    {
        $url = getenv('IDENTITY_SCHOOL_URL');
        $secret = getenv('IDENTITY_SCHOOL_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            return null;
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint(
            'identity', 'school', $url, $secret, ! $this->app->environment('production'),
        ));
    }

    private function contractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';
        if (is_dir($candidate.'/_shared')) {
            return $candidate;
        }

        return dirname(__DIR__, 4).'/contracts';
    }

    /** A2.4: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(SettingsPort::class, PlatformSettingsPort::class);
        $this->app->bind(Application\Ports\School\CrisisStakeholderReader::class, function (): Application\Ports\School\CrisisStakeholderReader {
            $client = $this->schoolClient();

            return $client === null ? new Infrastructure\Unavailable\SchoolCrisisStakeholderReader : new Infrastructure\Clients\School\HttpCrisisStakeholderReader($client, $this->app->make(TenantContext::class));
        });
    }
}
