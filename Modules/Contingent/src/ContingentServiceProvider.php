<?php

namespace Contingent;

use Contingent\Application\Enrollment\ActivateEnrollment;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\JournalStudentReader;
use Contingent\Domain\Fsm\EnrollmentMachine;
use Contingent\Infrastructure\ActiveStudentRosterEloquentReader;
use Contingent\Infrastructure\Enrollment\EnrollmentWriteGuard;
use Contingent\Infrastructure\SchoolMembershipEloquentReader;
use Identity\Contracts\SchoolMembershipReader;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\StateMachinePort;
use SchoolOrg\Contracts\ActiveStudentRoster;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class ContingentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: JournalStudentReader::class, concrete: Infrastructure\JournalStudentReader::class);
        $this->app->bind(abstract: ActiveStudentRoster::class, concrete: ActiveStudentRosterEloquentReader::class);
        $this->app->bind(abstract: EnrollmentService::class, concrete: ActivateEnrollment::class);
        $this->app->bind(abstract: SchoolMembershipReader::class, concrete: SchoolMembershipEloquentReader::class);
    }

    public function boot(): void
    {
        $this->app->make(StateMachinePort::class)->registerCreation(subjectType: 'enrollment', edge: 'enrollment.activate', transitionFactory: fn () => $this->app->make(EnrollmentMachine::class)->transition());
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $event->connection->beforeExecuting(fn (string $sql) => $this->app->make(EnrollmentWriteGuard::class)->check($sql));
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
