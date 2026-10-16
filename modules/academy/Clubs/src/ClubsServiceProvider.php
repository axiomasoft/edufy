<?php

namespace Clubs;

use Clubs\Application\Membership\ClubMembershipWriteGuard;
use Clubs\Application\Membership\ClubMembershipWriter;
use Clubs\Application\Membership\MembershipAuthorization;
use Clubs\Application\Ports\Files\ReplaceAttachments;
use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Clubs\Application\Ports\Identity\PlatformModerationReader;
use Clubs\Application\Ports\Identity\SchoolMembershipReader;
use Clubs\Application\Ports\Identity\SchoolPermissionReader;
use Clubs\Application\Ports\Identity\StudentAgeReader;
use Clubs\Application\Ports\Notifications\CategoryRegistry;
use Clubs\Application\Ports\Platform\LifecycleSchoolDirectory;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Application\Ports\School\ApprovedStaffVerificationReader;
use Clubs\Application\Ports\School\PrescreenPort;
use Clubs\Application\Ports\School\SanctionGate;
use Clubs\Application\Ports\School\ScheduleSource;
use Clubs\Application\Ports\School\SchoolIntervals;
use Clubs\Application\Ports\School\SchoolParticipants;
use Clubs\Application\Ports\School\SchoolReader;
use Clubs\Application\Ports\School\StudentLessonReader;
use Clubs\Application\Ports\School\TeachingSanctionReader;
use Clubs\Contracts\ClubAttendanceWriter;
use Clubs\Contracts\ClubMembershipObservation;
use Clubs\Contracts\ClubMembershipReader;
use Clubs\Contracts\ClubMembershipService;
use Clubs\Contracts\ClubScheduleWriter;
use Clubs\Contracts\PreparedFileBinding;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSchedule;
use Clubs\Domain\Models\ClubSession;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Infrastructure\Clients\Files\HttpFilesReplaceAttachments;
use Clubs\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Clubs\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use Clubs\Infrastructure\Clients\Platform\HttpLifecycleSchoolDirectory;
use Clubs\Infrastructure\Clients\School\HttpScheduleSource;
use Clubs\Infrastructure\Clients\School\HttpSchoolIntervals;
use Clubs\Infrastructure\Clients\School\HttpSchoolParticipants;
use Clubs\Infrastructure\Clients\School\HttpSchoolReader;
use Clubs\Infrastructure\Clients\School\HttpStudentLessonReader;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Clubs\Infrastructure\Composition\AcademyOperations;
use Clubs\Infrastructure\Erasure\ClubRetainHandler;
use Clubs\Infrastructure\Files\K2Binding;
use Clubs\Infrastructure\Settings\PolicySnapshotSettings;
use Clubs\Infrastructure\Tenancy\ClubsTenantSqlExemption;
use Clubs\Infrastructure\Unavailable\IdentityPlatformModerationReader;
use Clubs\Infrastructure\Unavailable\IdentitySchoolMembershipReader;
use Clubs\Infrastructure\Unavailable\IdentitySchoolPermissionReader;
use Clubs\Infrastructure\Unavailable\NotificationsCategoryRegistry;
use Clubs\Infrastructure\Unavailable\SchoolApprovedStaffVerificationReader;
use Clubs\Infrastructure\Unavailable\SchoolPrescreenPort;
use Clubs\Infrastructure\Unavailable\SchoolSanctionGate;
use Clubs\Infrastructure\Unavailable\SchoolTeachingSanctionReader;
use Clubs\Presentation\Internal\ClubReaderHandlers;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\InMemoryIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class ClubsServiceProvider extends ServiceProvider
{
    private ?\WeakMap $guardedConnections = null;

    public function register(): void
    {
        $this->registerWire();
        // C3.1: the policy snapshot pull identifies this service as the platform caller.
        if (config('wire.platform.caller') === null) {
            config()->set('wire.platform.caller', 'academy');
        }
        $this->app->bind(PreparedFileBinding::class, K2Binding::class);
        $this->registerUnavailableAdapters();
        $pending = AcademyOperations::pending();
        $this->app->beforeResolving(static function (string $target) use ($pending): void {
            if (isset($pending[$target])) {
                AcademyAdmission::require($pending[$target]);
            }
        });
        $this->app->scoped(abstract: Contracts\ClubVettingProcess::class, concrete: Application\Vetting\ClubVettingProcessHandler::class);
        $this->app->scoped(abstract: Contracts\ClubLeadership::class, concrete: Infrastructure\Vetting\ClubLeadershipReader::class);
        $this->app->scoped(abstract: ClubMembershipReader::class, concrete: Infrastructure\ClubMembershipEloquentReader::class);
        $this->app->scoped(abstract: Contracts\ClubVettingAudienceReader::class, concrete: Infrastructure\Vetting\ClubVettingAudienceReaderImpl::class);
        $this->app->bind(abstract: ClubMembershipService::class, concrete: ClubMembershipWriter::class);
        $this->app->scoped(MembershipAuthorization::class);
        $this->app->alias(MembershipAuthorization::class, ClubMembershipObservation::class);
        $this->app->scoped(abstract: ClubScheduleWriter::class, concrete: Application\Schedule\OpenScheduleRow::class);
        $this->app->scoped(abstract: ClubAttendanceWriter::class, concrete: Application\Sessions\MarkAttendance::class);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new ClubsTenantSqlExemption);
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(self::class, 'org_clubs', 'org_club_staff', 'org_club_members', 'org_club_schedules', 'org_club_sessions', 'org_club_attendance', 'org_club_staff_verifications');
        if ($this->app->runningInConsole()) {
            $this->commands([
                Presentation\Console\MaterializeClubSessionsCommand::class,
                Presentation\Console\ExpireClubPrescreenHoldCommand::class,
                Presentation\Console\RunClubDetectorsCommand::class,
            ]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('clubs:expire-prescreen-holds')->everyMinute()->withoutOverlapping()
                ->before(fn () => AcademyAdmission::require('academy.vetting.expire_holds'));
        });
        $machines = $this->app->make(StateMachineRegistrar::class);
        $machines->register(subjectType: 'club_vetting', modelClass: Domain\Models\ClubStaffVerification::class, edges: $this->app->make(Domain\Fsm\ClubVettingMachine::class)->transitions());
        $machines->registerCreation(subjectType: 'club_vetting', edge: 'club_vetting.submit', transitionFactory: fn () => $this->app->make(Domain\Fsm\ClubVettingMachine::class)->creation());
        $machines->registerCreation(subjectType: 'club_vetting', edge: 'club_vetting.fast_track_from_existing', transitionFactory: fn () => $this->app->make(Domain\Fsm\ClubVettingMachine::class)->fastTrackCreation());
        $machines->register(subjectType: 'club', modelClass: ClubMember::class, edges: $this->app->make(Domain\Fsm\ClubMembershipMachine::class)->transitions());
        $machines->registerCreation(subjectType: 'club', edge: 'club.request', transitionFactory: fn () => $this->app->make(Domain\Fsm\ClubMembershipMachine::class)->creation());
        $this->app->make(AttachmentRegistrar::class)->register(attachableType: Domain\Models\ClubStaffVerification::class, visibility: function () {
            AcademyAdmission::require('academy.files.verification_visibility');

            return $this->app->make(Infrastructure\Files\ClubVerificationAttachable::class);
        });
        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'org_club_staff_verifications', handler: Infrastructure\Vetting\ClubVerificationRetainHandler::class, models: [Domain\Models\ClubStaffVerification::class], retentionBasis: 'D246 / DP-08 §2.3: история допуска руководителя сохраняется; автоматическое каскадное удаление запрещено.');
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

        $modulePath = dirname(__DIR__);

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

    /** A2.5: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(ScheduleSource::class, fn (): ScheduleSource => new HttpScheduleSource($this->schoolClient(), function (string $purpose): CallContext {
            $key = $this->app->make(TenantContext::class)->key();
            $school = $key->type === 'school' ? $key->id : null;

            return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => $school === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $school, 'purpose' => $purpose]);
        }));
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(SchoolReader::class, fn (): SchoolReader => new HttpSchoolReader($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(ParentRelationshipReader::class, fn (): ParentRelationshipReader => new HttpParentRelationshipReader($this->ownerClient('identity'), $this->platformContext('identity')));
        $this->app->bind(StudentLessonReader::class, fn (): StudentLessonReader => new HttpStudentLessonReader($this->schoolClient(),
            fn (string $schoolId, string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose])));
        $this->app->bind(SchoolIntervals::class, fn (): SchoolIntervals => new HttpSchoolIntervals($this->schoolClient(), fn (string $schoolId, string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose])));
        $this->app->bind(SchoolParticipants::class, fn (): SchoolParticipants => new HttpSchoolParticipants($this->schoolClient(), fn (string $schoolId, string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose])));
        $this->app->bind(ApprovedStaffVerificationReader::class, SchoolApprovedStaffVerificationReader::class);
        $this->app->bind(PrescreenPort::class, SchoolPrescreenPort::class);
        $this->app->bind(ReplaceAttachments::class, fn (): ReplaceAttachments => new HttpFilesReplaceAttachments($this->filesClient(), $this->filesContext()));
        $this->app->bind(SanctionGate::class, SchoolSanctionGate::class);
        $this->app->bind(TeachingSanctionReader::class, SchoolTeachingSanctionReader::class);
        $this->app->bind(PlatformModerationReader::class, IdentityPlatformModerationReader::class);
        $this->app->bind(SchoolPermissionReader::class, IdentitySchoolPermissionReader::class);
        $this->app->bind(StudentAgeReader::class, fn (): StudentAgeReader => new HttpStudentAgeReader($this->ownerClient('identity'), $this->platformContext('identity')));
        $this->app->bind(CategoryRegistry::class, NotificationsCategoryRegistry::class);
        $this->app->bind(SchoolMembershipReader::class, IdentitySchoolMembershipReader::class);
        $this->app->bind(LifecycleSchoolDirectory::class, fn (): LifecycleSchoolDirectory => new HttpLifecycleSchoolDirectory($this->ownerClient('platform'), $this->platformContext('platform')));
    }

    private function filesClient(): WireClient
    {
        $secret = getenv('ACADEMY_FILES_CREDENTIAL');
        $url = getenv('ACADEMY_FILES_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('academy.files.replace_attachments.replace', 'files', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('academy', 'files', $url, $secret, $testing));
    }

    /** C1.2: wire client of the school owner (ACADEMY_SCHOOL_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function schoolClient(): WireClient
    {
        $secret = getenv('ACADEMY_SCHOOL_CREDENTIAL');
        $url = getenv('ACADEMY_SCHOOL_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('academy.school', 'school', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('academy', 'school', $url, $secret, $testing));
    }

    /** C3.1: wire client of an owner (ACADEMY_<OWNER>_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function ownerClient(string $owner): WireClient
    {
        $env = 'ACADEMY_'.strtoupper($owner);
        $secret = getenv($env.'_CREDENTIAL');
        $url = getenv($env.'_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('academy.'.$owner, $owner, 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('academy', $owner, $url, $secret, $testing));
    }

    /** @return \Closure(string): CallContext */
    private function platformContext(string $owner): \Closure
    {
        return static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => $owner, 'id' => null, 'purpose' => $purpose]);
    }

    /** @return \Closure(string, string): CallContext */
    private function schoolContext(): \Closure
    {
        return static fn (string $schoolId, string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose]);
    }

    /** @return \Closure(string): CallContext */
    private function filesContext(): \Closure
    {
        return fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'academy', 'owner' => 'files', 'id' => null, 'purpose' => $purpose]);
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

    /** C3.1: the academy owner boundary (contracts/academy/http/v1); one handler per served operation. */
    private function registerWire(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/wire.php', 'academy.wire');
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $catalog = new ContractCatalog($this->contractsDir());
            $handlers = new HandlerRegistry($catalog, 'academy');
            $handlers->bind('academy.club_leadership.can_lead', fn ($r) => $this->app->make(ClubReaderHandlers::class)->canLead($r));
            $handlers->bind('academy.club_membership_reader.is_active_member', fn ($r) => $this->app->make(ClubReaderHandlers::class)->isActiveMember($r));
            $handlers->bind('academy.club_membership_reader.belongs_to_school', fn ($r) => $this->app->make(ClubReaderHandlers::class)->belongsToSchool($r));
            $entries = config('academy.wire.credentials');

            return new WireKernel(
                catalog: $catalog,
                owner: 'academy',
                credentials: new CredentialStore('academy', is_array($entries) ? $entries : [], $this->app->environment('production')),
                handlers: $handlers,
                registry: new InMemoryIdempotencyRegistry,
            );
        });
    }
}
