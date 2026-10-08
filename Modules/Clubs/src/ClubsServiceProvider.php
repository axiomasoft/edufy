<?php

namespace Clubs;

use Clubs\Application\Membership\ClubMembershipWriteGuard;
use Clubs\Application\Membership\ClubMembershipWriter;
use Clubs\Contracts\ClubAttendanceWriter;
use Clubs\Contracts\ClubMembershipReader;
use Clubs\Contracts\ClubMembershipService;
use Clubs\Contracts\ClubScheduleWriter;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSchedule;
use Clubs\Domain\Models\ClubSession;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Infrastructure\Erasure\ClubRetainHandler;
use App\Runtime\RuntimeSelection;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Clubs\Infrastructure\Composition\AcademyOperations;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class ClubsServiceProvider extends ServiceProvider
{
    private ?\WeakMap $guardedConnections = null;

    public function register(): void
    {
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
        $this->app->scoped(abstract: ClubScheduleWriter::class, concrete: Application\Schedule\OpenScheduleRow::class);
        $this->app->scoped(abstract: ClubAttendanceWriter::class, concrete: Application\Sessions\MarkAttendance::class);
    }

    public function boot(): void
    {
        $selection = $this->app->make(RuntimeSelection::class);
        if (in_array($selection->process(), ['console', 'scheduler'], true)) {
            $this->commands([
                Presentation\Console\MaterializeClubSessionsCommand::class,
                Presentation\Console\ExpireClubPrescreenHoldCommand::class,
                Presentation\Console\RunClubDetectorsCommand::class,
            ]);
        }
        if ($selection->isProcess('scheduler')) {
            $this->app->make(Schedule::class)->command('clubs:expire-prescreen-holds')->everyMinute()->withoutOverlapping()
                ->before(fn () => AcademyAdmission::require('academy.vetting.expire_holds'));
        }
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

        if ($selection->isProcess('console') && is_dir($modulePath.'/database/migrations')) {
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
}
