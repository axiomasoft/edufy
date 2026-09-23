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
use Files\Contracts\AttachableRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\StateMachinePort;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class ClubsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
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
        $this->commands([
            Presentation\Console\MaterializeClubSessionsCommand::class,
            Presentation\Console\ExpireClubPrescreenHoldCommand::class,
            Presentation\Console\RunClubDetectorsCommand::class,
        ]);
        $this->app->make(Schedule::class)->command('clubs:expire-prescreen-holds')->everyMinute()->withoutOverlapping();
        $machines = $this->app->make(StateMachinePort::class);
        $machines->register(subjectType: 'club_vetting', modelClass: Domain\Models\ClubStaffVerification::class, edges: $this->app->make(Domain\Fsm\ClubVettingMachine::class)->transitions());
        $machines->registerCreation(subjectType: 'club_vetting', edge: 'club_vetting.submit', transitionFactory: fn () => $this->app->make(Domain\Fsm\ClubVettingMachine::class)->creation());
        $machines->registerCreation(subjectType: 'club_vetting', edge: 'club_vetting.fast_track_from_existing', transitionFactory: fn () => $this->app->make(Domain\Fsm\ClubVettingMachine::class)->fastTrackCreation());
        $machines->register(subjectType: 'club', modelClass: ClubMember::class, edges: $this->app->make(Domain\Fsm\ClubMembershipMachine::class)->transitions());
        $machines->registerCreation(subjectType: 'club', edge: 'club.request', transitionFactory: fn () => $this->app->make(Domain\Fsm\ClubMembershipMachine::class)->creation());
        $this->app->make(AttachableRegistry::class)->register(attachableType: Domain\Models\ClubStaffVerification::class, visibility: fn () => $this->app->make(Infrastructure\Files\ClubVerificationAttachable::class));
        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'org_club_staff_verifications', handler: Infrastructure\Vetting\ClubVerificationRetainHandler::class, models: [Domain\Models\ClubStaffVerification::class], retentionBasis: 'D246 / DP-08 §2.3: история допуска руководителя сохраняется; автоматическое каскадное удаление запрещено.');
        $this->app->make(DataLifecycleRegistry::class)->registerErasure(
            contour: 'org_clubs',
            handler: ClubRetainHandler::class,
            models: [Club::class, ClubStaff::class, ClubMember::class, ClubSchedule::class, ClubSession::class, ClubAttendance::class],
            retentionBasis: 'DP-08 §2.3: история участия и посещаемости секций сохраняется как учебный факт.',
        );

        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $event->connection->beforeExecuting(fn (string $sql) => $this->app->make(ClubMembershipWriteGuard::class)->check(sql: $sql, connection: $event->connection));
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
