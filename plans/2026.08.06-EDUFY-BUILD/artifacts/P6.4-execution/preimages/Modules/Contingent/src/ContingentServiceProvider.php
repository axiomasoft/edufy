<?php

namespace Contingent;

use Contingent\Application\Documents\ContingentAttachmentVisibility;
use Contingent\Application\Documents\ExportStudentFile;
use Contingent\Application\ClassTransfer\ClassGroupMembershipProcessHandler;
use Contingent\Application\ClassTransfer\ClassTransferProcessHandler;
use Contingent\Application\Expulsion\ExpulsionProcessHandler;
use Contingent\Application\Enrollment\EnrollmentWriter;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\ClassGroupMembershipProcess;
use Contingent\Contracts\ClassTransferProcess;
use Contingent\Contracts\ExpulsionProcess;
use Contingent\Contracts\JournalStudentReader;
use Contingent\Contracts\StudentFileExport;
use Contingent\Domain\Fsm\EnrollmentMachine;
use Contingent\Domain\Fsm\ClassGroupMembershipMachine;
use Contingent\Domain\Fsm\ClassTransferMachine;
use Contingent\Domain\Fsm\ExpulsionMachine;
use Contingent\Domain\Fsm\MachineRegistry;
use Contingent\Domain\Models\ClassTransfer;
use Contingent\Domain\Models\Consent;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\EnrollmentOrder;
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
use Files\Contracts\AttachableRegistry;
use Identity\Contracts\SchoolMembershipReader;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\NamedStateCarrier;
use Platform\Contracts\StateMachinePort;
use SchoolOrg\Domain\Models\ClassGroupMember;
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
        $this->app->bind(abstract: ClassGroupMembershipProcess::class, concrete: ClassGroupMembershipProcessHandler::class);
        $this->app->bind(abstract: ClassTransferProcess::class, concrete: ClassTransferProcessHandler::class);
        $this->app->bind(abstract: ExpulsionProcess::class, concrete: ExpulsionProcessHandler::class);
        $this->app->bind(abstract: StudentFileExport::class, concrete: ExportStudentFile::class);
        $this->app->bind(abstract: SchoolMembershipReader::class, concrete: SchoolMembershipEloquentReader::class);
    }

    public function boot(): void
    {
        $machines = $this->app->make(StateMachinePort::class);
        $machines->register(subjectType: 'expulsion', modelClass: StudentExpulsion::class, edges: $this->app->make(ExpulsionMachine::class)->transitions());
        $machines->register(subjectType: 'class_transfer', modelClass: ClassTransfer::class, edges: $this->app->make(ClassTransferMachine::class)->transitions());
        $machines->register(
            subjectType: 'class_group_membership',
            modelClass: ClassGroupMember::class,
            edges: $this->app->make(ClassGroupMembershipMachine::class)->transitions(),
            carrier: new NamedStateCarrier(
                fields: ['left_at'],
                read: fn (array $snapshot): string => $snapshot['left_at'] === null ? 'assigned' : 'unassigned',
                successorId: fn (mixed $result, string $currentId): string => is_string($result) ? $result : $currentId,
            ),
        );
        foreach (['transfer' => StudentTransfer::class, 'vetting' => StaffVerification::class] as $type => $model) {
            $machines->register(subjectType: $type, modelClass: $model, edges: []);
        }
        $this->app->singleton(MachineRegistry::class);

        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'idt_archive', handler: ContingentRetainHandler::class, models: [Consent::class, ParentLink::class, SchoolEnrollment::class, StudentEnrollment::class, SchoolStaff::class, EnrollmentLeave::class, StudentTransfer::class, StudentExpulsion::class, ClassTransfer::class, StaffVerification::class, EnrollmentOrder::class, EducationDocument::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён.');

        $attachments = $this->app->make(AttachableRegistry::class);
        $visibility = $this->app->make(ContingentAttachmentVisibility::class);
        $attachments->register(attachableType: EnrollmentOrder::class, visibility: $visibility);
        $attachments->register(attachableType: EducationDocument::class, visibility: $visibility);

        $this->app->make(StateMachinePort::class)->registerCreation(subjectType: 'enrollment', edge: 'enrollment.activate', transitionFactory: fn () => $this->app->make(EnrollmentMachine::class)->transition());
        $machines->registerCreation(subjectType: 'expulsion', edge: 'expulsion.request', transitionFactory: fn () => $this->app->make(ExpulsionMachine::class)->creation());
        $machines->registerCreation(subjectType: 'class_transfer', edge: 'class_transfer.request', transitionFactory: fn () => $this->app->make(ClassTransferMachine::class)->creation());
        $machines->registerCreation(subjectType: 'class_group_membership', edge: 'class_transfer.assign_group', transitionFactory: fn () => $this->app->make(ClassGroupMembershipMachine::class)->creation());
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
