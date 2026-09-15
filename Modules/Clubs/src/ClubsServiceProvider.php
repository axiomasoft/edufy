<?php

namespace Clubs;

use Files\Contracts\AttachableRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\StateMachinePort;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class ClubsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(abstract: Contracts\ClubVettingProcess::class, concrete: Application\Vetting\ClubVettingProcessHandler::class);
        $this->app->scoped(abstract: Contracts\ClubLeadership::class, concrete: Infrastructure\Vetting\ClubLeadershipReader::class);
        $this->app->scoped(abstract: Contracts\ClubVettingAudienceReader::class, concrete: Infrastructure\Vetting\ClubVettingAudienceReaderImpl::class);
    }

    public function boot(): void
    {
        $this->commands([Presentation\Console\ExpireClubPrescreenHoldCommand::class]);
        $this->app->make(Schedule::class)->command('clubs:expire-prescreen-holds')->everyMinute()->withoutOverlapping();
        $machines = $this->app->make(StateMachinePort::class);
        $machines->register(subjectType: 'club_vetting', modelClass: Domain\Models\ClubStaffVerification::class, edges: $this->app->make(Domain\Fsm\ClubVettingMachine::class)->transitions());
        $machines->registerCreation(subjectType: 'club_vetting', edge: 'club_vetting.submit', transitionFactory: fn () => $this->app->make(Domain\Fsm\ClubVettingMachine::class)->creation());
        $machines->registerCreation(subjectType: 'club_vetting', edge: 'club_vetting.fast_track_from_existing', transitionFactory: fn () => $this->app->make(Domain\Fsm\ClubVettingMachine::class)->fastTrackCreation());
        $this->app->make(AttachableRegistry::class)->register(attachableType: Domain\Models\ClubStaffVerification::class, visibility: fn () => $this->app->make(Infrastructure\Files\ClubVerificationAttachable::class));
        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'org_club_staff_verifications', handler: Infrastructure\Vetting\ClubVerificationRetainHandler::class, models: [Domain\Models\ClubStaffVerification::class], retentionBasis: 'D246 / DP-08 §2.3: история допуска руководителя сохраняется; автоматическое каскадное удаление запрещено.');
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
