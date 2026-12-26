<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Providers;

use Clubs\Application\Membership\ClubMembershipWriteGuard;
use Clubs\Application\Membership\ClubMembershipWriter;
use Clubs\Application\Membership\MembershipAuthorization;
use Clubs\Application\Ports\Files\ReplaceAttachments;
use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Clubs\Application\Ports\Identity\PlatformModerationReader;
use Clubs\Application\Ports\Identity\StudentAgeReader;
use Clubs\Application\Ports\Platform\LifecycleSchoolDirectory;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Application\Ports\School\ApprovedStaffVerificationReader;
use Clubs\Application\Ports\School\PrescreenPort;
use Clubs\Application\Ports\School\SanctionGate;
use Clubs\Application\Ports\School\ScheduleSource;
use Clubs\Application\Ports\School\SchoolIntervals;
use Clubs\Application\Ports\School\SchoolMembershipReader;
use Clubs\Application\Ports\School\SchoolParticipants;
use Clubs\Application\Ports\School\SchoolPermissionReader;
use Clubs\Application\Ports\School\SchoolReader;
use Clubs\Application\Ports\School\StudentLessonReader;
use Clubs\Application\Ports\School\TeachingSanctionReader;
use Clubs\Application\Schedule\OpenScheduleRow;
use Clubs\Application\Sessions\MarkAttendance;
use Clubs\Application\Vetting\ClubVettingProcessHandler;
use Clubs\Contracts\ClubAttendanceWriter;
use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubMembershipObservation;
use Clubs\Contracts\ClubMembershipReader;
use Clubs\Contracts\ClubMembershipService;
use Clubs\Contracts\ClubScheduleWriter;
use Clubs\Contracts\ClubVettingAudienceReader;
use Clubs\Contracts\ClubVettingProcess;
use Clubs\Contracts\PreparedFileBinding;
use Clubs\Domain\Fsm\ClubMembershipMachine;
use Clubs\Domain\Fsm\ClubVettingMachine;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSchedule;
use Clubs\Domain\Models\ClubSession;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Infrastructure\Clients\Files\HttpFilesReplaceAttachments;
use Clubs\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Clubs\Infrastructure\Clients\Identity\HttpPlatformModerationReader;
use Clubs\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use Clubs\Infrastructure\Clients\Identity\IdentityPrincipals;
use Clubs\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use Clubs\Infrastructure\ClubMembershipEloquentReader;
use Clubs\Infrastructure\Composition\SchoolAdmission;
use Clubs\Infrastructure\Composition\SchoolOperations;
use Clubs\Infrastructure\Erasure\ClubRetainHandler;
use Clubs\Infrastructure\Files\ClubVerificationAttachable;
use Clubs\Infrastructure\Files\K2Binding;
use Clubs\Infrastructure\School\LocalApprovedStaffVerificationReader;
use Clubs\Infrastructure\School\LocalPrescreenPort;
use Clubs\Infrastructure\School\LocalSanctionGate;
use Clubs\Infrastructure\School\LocalScheduleSource;
use Clubs\Infrastructure\School\LocalSchoolIntervals;
use Clubs\Infrastructure\School\LocalSchoolMembershipReader;
use Clubs\Infrastructure\School\LocalSchoolParticipants;
use Clubs\Infrastructure\School\LocalSchoolPermissionReader;
use Clubs\Infrastructure\School\LocalSchoolReader;
use Clubs\Infrastructure\School\LocalStudentLessonReader;
use Clubs\Infrastructure\School\LocalTeachingSanctionReader;
use Clubs\Infrastructure\Settings\PolicySnapshotSettings;
use Clubs\Infrastructure\Tenancy\ClubsTenantSqlExemption;
use Clubs\Infrastructure\Vetting\ClubLeadershipReader;
use Clubs\Infrastructure\Vetting\ClubVerificationRetainHandler;
use Clubs\Infrastructure\Vetting\ClubVettingAudienceReaderImpl;
use Clubs\Presentation\Console\ExpireClubPrescreenHoldCommand;
use Clubs\Presentation\Console\MaterializeClubSessionsCommand;
use Clubs\Presentation\Console\RunClubDetectorsCommand;
use Clubs\Presentation\Internal\ClubMembershipHandlers;
use Clubs\Presentation\Internal\ClubVettingAudienceContribution;
use Clubs\Presentation\Internal\ClubVisibilityHandler;
use Contingent\Contracts\AudienceContributionsPort;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use SchoolOrg\Contracts\SchoolWireHandlers;
use SchoolOrg\Contracts\VisibilityDispatcherPort;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class ClubsServiceProviderRegistration extends ServiceProvider
{
    private ?\WeakMap $guardedConnections = null;

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/lifecycle-school-directory.php', 'clubs.lifecycle_school_directory');
        $this->registerWire();
        // the policy snapshot pull identifies this service as the platform caller.
        if (config('wire.platform.caller') === null) {
            config()->set('wire.platform.caller', 'school');
        }
        $this->app->bind(PreparedFileBinding::class, K2Binding::class);
        $this->registerConsumerAdapters();
        $pending = SchoolOperations::pending();
        $this->app->beforeResolving(static function (string $target) use ($pending): void {
            if (isset($pending[$target])) {
                SchoolAdmission::require($pending[$target]);
            }
        });
        $this->app->scoped(abstract: ClubVettingProcess::class, concrete: ClubVettingProcessHandler::class);
        $this->app->scoped(abstract: ClubLeadership::class, concrete: ClubLeadershipReader::class);
        $this->app->scoped(abstract: ClubMembershipReader::class, concrete: ClubMembershipEloquentReader::class);
        $this->app->scoped(abstract: ClubVettingAudienceReader::class, concrete: ClubVettingAudienceReaderImpl::class);
        $this->app->bind(abstract: ClubMembershipService::class, concrete: ClubMembershipWriter::class);
        $this->app->scoped(MembershipAuthorization::class);
        $this->app->alias(MembershipAuthorization::class, ClubMembershipObservation::class);
        $this->app->scoped(abstract: ClubScheduleWriter::class, concrete: OpenScheduleRow::class);
        $this->app->scoped(abstract: ClubAttendanceWriter::class, concrete: MarkAttendance::class);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new ClubsTenantSqlExemption);
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(static::class, 'org_clubs', 'org_club_staff', 'org_club_members', 'org_club_schedules', 'org_club_sessions', 'org_club_attendance', 'org_club_staff_verifications');
        if ($this->app->runningInConsole()) {
            $this->commands([
                MaterializeClubSessionsCommand::class,
                ExpireClubPrescreenHoldCommand::class,
                RunClubDetectorsCommand::class,
            ]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('clubs:expire-prescreen-holds')->everyMinute()->withoutOverlapping()
                ->before(fn () => SchoolAdmission::require('school.vetting.expire_holds'));
        });
        $machines = $this->app->make(StateMachineRegistrar::class);
        $machines->register(subjectType: 'club_vetting', modelClass: ClubStaffVerification::class, edges: $this->app->make(ClubVettingMachine::class)->transitions());
        $machines->registerCreation(subjectType: 'club_vetting', edge: 'club_vetting.submit', transitionFactory: fn () => $this->app->make(ClubVettingMachine::class)->creation());
        $machines->registerCreation(subjectType: 'club_vetting', edge: 'club_vetting.fast_track_from_existing', transitionFactory: fn () => $this->app->make(ClubVettingMachine::class)->fastTrackCreation());
        $machines->register(subjectType: 'club', modelClass: ClubMember::class, edges: $this->app->make(ClubMembershipMachine::class)->transitions());
        $machines->registerCreation(subjectType: 'club', edge: 'club.request', transitionFactory: fn () => $this->app->make(ClubMembershipMachine::class)->creation());
        $this->app->make(AttachmentRegistrar::class)->register(attachableType: ClubStaffVerification::class, visibility: function () {
            SchoolAdmission::require('school.files.verification_visibility');

            return $this->app->make(ClubVerificationAttachable::class);
        });
        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'org_club_staff_verifications', handler: ClubVerificationRetainHandler::class, models: [ClubStaffVerification::class], retentionBasis: 'D246 / DP-08 §2.3: история допуска руководителя сохраняется; автоматическое каскадное удаление запрещено.');
        $this->app->make(LifecycleRegistrar::class)->registerErasure(
            contour: 'org_clubs',
            handler: ClubRetainHandler::class,
            models: [Club::class, ClubStaff::class, ClubMember::class, ClubSchedule::class, ClubSession::class, ClubAttendance::class],
            retentionBasis: 'DP-08 §2.3: история участия и посещаемости секций сохраняется как учебный факт.',
        );

        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->bindMembershipWriteGuard($event->connection);
        });

        foreach (DB::getConnections() as $connection) {
            $this->bindMembershipWriteGuard($connection);
        }

        $modulePath = dirname(__DIR__, 3);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }

    private function bindMembershipWriteGuard(Connection $connection): void
    {
        $this->guardedConnections ??= new \WeakMap;
        if (isset($this->guardedConnections[$connection])) {
            return;
        }
        $connection->beforeExecuting(fn (string $sql) => $this->app->make(ClubMembershipWriteGuard::class)->check(sql: $sql, connection: $connection));
        $this->guardedConnections[$connection] = true;
    }

    /** School ports delegate locally; external owner ports retain their configured consumer adapters. */
    private function registerConsumerAdapters(): void
    {
        $this->app->bind(ApprovedStaffVerificationReader::class, LocalApprovedStaffVerificationReader::class);
        $this->app->bind(PrescreenPort::class, LocalPrescreenPort::class);
        $this->app->bind(SanctionGate::class, LocalSanctionGate::class);
        $this->app->bind(ScheduleSource::class, LocalScheduleSource::class);
        $this->app->bind(SchoolIntervals::class, LocalSchoolIntervals::class);
        $this->app->bind(SchoolParticipants::class, LocalSchoolParticipants::class);
        $this->app->bind(SchoolReader::class, LocalSchoolReader::class);
        $this->app->bind(StudentLessonReader::class, LocalStudentLessonReader::class);
        $this->app->bind(TeachingSanctionReader::class, LocalTeachingSanctionReader::class);
        $this->app->bind(SchoolMembershipReader::class, LocalSchoolMembershipReader::class);
        $this->app->bind(SchoolPermissionReader::class, LocalSchoolPermissionReader::class);
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(ParentRelationshipReader::class, fn (): ParentRelationshipReader => new HttpParentRelationshipReader($this->ownerClient('identity'), $this->platformContext('identity')));
        $this->app->bind(ReplaceAttachments::class, fn (): ReplaceAttachments => new HttpFilesReplaceAttachments($this->filesClient(), $this->filesContext()));
        $this->app->bind(PlatformModerationReader::class, HttpPlatformModerationReader::class);
        $this->app->scoped(IdentityPrincipals::class, fn (): IdentityPrincipals => new IdentityPrincipals($this->ownerClient('identity')));
        $this->app->bind(StudentAgeReader::class, HttpStudentAgeReader::class);
        $this->app->bind(LifecycleSchoolDirectory::class, fn (): LifecycleSchoolDirectory => $this->acknowledgedSchoolDirectory());
    }

    /** Dedicated ACK read credential; no inventory or deletion authority. */
    private function acknowledgedSchoolDirectory(): HttpAcknowledgedLifecycleSchoolDirectory
    {
        $capability = 'school.platform.lifecycle_school_directory.read';
        $url = config('clubs.lifecycle_school_directory.url');
        $parts = is_string($url) ? parse_url($url) : false;
        $credential = config('clubs.lifecycle_school_directory.credential');
        $secret = is_array($credential) ? ($credential['secret'] ?? null) : null;
        if (config('clubs.lifecycle_school_directory.enabled') !== true
            || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || ! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url) !== 0
            || ! is_string($secret) || preg_match('/\A[A-Za-z0-9._~+\/-]{32,}={0,2}\z/', $secret) !== 1
            || $secret === getenv('SCHOOL_PLATFORM_CREDENTIAL')
            || ($credential['caller'] ?? null) !== 'school' || ($credential['owner'] ?? null) !== 'platform'
            || ($credential['operations'] ?? null) !== ['platform.lifecycle_school_directory.read']) {
            throw new CapabilityUnavailable($capability, 'school', 'ack_directory_configuration_incomplete');
        }
        ServiceCatalog::requireCapability($capability, 'school');
        if ((ServiceCatalog::read('capabilities.json')['capabilities'][$capability]['owner'] ?? null) !== 'school') {
            throw new CapabilityUnavailable($capability, 'school', 'ack_directory_approval_owner_mismatch');
        }

        return new HttpAcknowledgedLifecycleSchoolDirectory($this->app->makeWith(WireClient::class, [
            'catalog' => new ContractCatalog($this->contractsDir()),
            'endpoint' => new OwnerEndpoint('school', 'platform', $url, $secret, testing: $this->app->environment('local', 'testing')),
        ]), $this->platformContext('platform'));
    }

    private function filesClient(): WireClient
    {
        $secret = getenv('SCHOOL_FILES_CREDENTIAL');
        $url = getenv('SCHOOL_FILES_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('school.files.replace_attachments.replace', 'files', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('school', 'files', $url, $secret, $testing));
    }

    /** wire client of an owner (SCHOOL_<OWNER>_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function ownerClient(string $owner): WireClient
    {
        $env = 'SCHOOL_'.strtoupper($owner);
        $secret = getenv($env.'_CREDENTIAL');
        $url = getenv($env.'_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('school.'.$owner, $owner, 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('school', $owner, $url, $secret, $testing));
    }

    /** @return \Closure(string): CallContext */
    private function platformContext(string $owner): \Closure
    {
        return static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => $owner, 'id' => null, 'purpose' => $purpose]);
    }

    /** @return \Closure(string): CallContext */
    private function filesContext(): \Closure
    {
        return fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'files', 'id' => null, 'purpose' => $purpose]);
    }

    private function contractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 6).'/contracts';
    }

    /** Clubs contributes handlers to the existing school owner boundary. */
    private function registerWire(): void
    {
        $this->callAfterResolving(SchoolWireHandlers::BINDING, function (HandlerRegistry $handlers): void {
            $membership = fn (): ClubMembershipHandlers => $this->app->make(ClubMembershipHandlers::class);
            $handlers->bind('school.club_membership.read', fn (OperationRequest $r): HandlerResult => $membership()->read($r));
            $handlers->bind('school.club_membership.change', fn (OperationRequest $r): HandlerResult => $membership()->change($r), fn (OperationRequest $r): string => $membership()->authorizeCommand($r), prepare: fn (OperationRequest $r, string $h, string $b) => $membership()->prepareCommand($r, $h, $b), revalidate: fn (OperationRequest $r): string => $membership()->revalidateCommand($r));
        });
        // school.audience.resolve is owned by Contingent; Clubs contributes its own selector without Contingent depending on Clubs.
        $this->callAfterResolving(AudienceContributionsPort::class, function (AudienceContributionsPort $contributions): void {
            $contributions->register(ClubVettingAudienceContribution::SELECTOR, fn (OperationRequest $r, ?string $schoolId): array => $this->app->make(ClubVettingAudienceContribution::class)->resolve($r, $schoolId));
        });
        // school.visibility.check is one operation owned by SchoolOrg; Clubs resolves its exact verification object type.
        $this->callAfterResolving(VisibilityDispatcherPort::class, function (VisibilityDispatcherPort $dispatcher): void {
            $dispatcher->register(ClubVisibilityHandler::OBJECT_TYPE, fn (OperationRequest $r): HandlerResult => $this->app->make(ClubVisibilityHandler::class)->check($r));
        });
    }
}
