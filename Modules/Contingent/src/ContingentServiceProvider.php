<?php

namespace Contingent;

use Contingent\Application\Enrollment\EnrollmentWriter;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\JournalStudentReader;
use Contingent\Domain\Fsm\EnrollmentMachine;
use Contingent\Domain\Fsm\MachineRegistry;
use Contingent\Domain\Models\ClassTransfer;
use Contingent\Domain\Models\Consent;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\ParentLink;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentExpulsion;
use Contingent\Domain\Models\StudentTransfer;
use Contingent\Infrastructure\ActiveStudentRosterEloquentReader;
use Contingent\Infrastructure\Enrollment\EnrollmentWriteGuard;
use Contingent\Infrastructure\Erasure\ContingentRetainHandler;
use Contingent\Infrastructure\SchoolMembershipEloquentReader;
use Identity\Contracts\SchoolMembershipReader;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\DataLifecycleRegistry;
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
        $this->app->bind(abstract: EnrollmentService::class, concrete: EnrollmentWriter::class);
        $this->app->bind(abstract: Contracts\TransferProcess::class, concrete: Application\Transfer\TransferProcessHandler::class);
        $this->app->bind(abstract: Contracts\RelocationRouter::class, concrete: Application\Relocation\ClassifyRelocation::class);
        $this->app->bind(abstract: SchoolMembershipReader::class, concrete: SchoolMembershipEloquentReader::class);
    }

    public function boot(): void
    {
        $this->app->make(StateMachinePort::class)->register(subjectType: 'transfer', modelClass: StudentTransfer::class, edges: $this->app->make(Domain\Fsm\TransferMachine::class)->transitions());
        foreach (['expulsion' => StudentExpulsion::class, 'class_transfer' => ClassTransfer::class, 'vetting' => StaffVerification::class] as $type => $model) {
            $this->app->make(StateMachinePort::class)->register(subjectType: $type, modelClass: $model, edges: []);
        }
        $this->app->singleton(MachineRegistry::class);
        $this->app->make(StateMachinePort::class)->registerCreation(subjectType: 'transfer', edge: 'transfer.initiate', transitionFactory: fn () => $this->app->make(Domain\Fsm\TransferMachine::class)->creation());

        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'idt_archive', handler: ContingentRetainHandler::class, models: [Consent::class, ParentLink::class, SchoolEnrollment::class, StudentEnrollment::class, SchoolStaff::class, EnrollmentLeave::class, StudentTransfer::class, StudentExpulsion::class, ClassTransfer::class, StaffVerification::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён.');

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
