<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Providers;

use Contingent\Application\ClassTransfer\ClassGroupMembershipProcessHandler;
use Contingent\Application\ClassTransfer\ClassTransferProcessHandler;
use Contingent\Application\Documents\ContingentAttachmentVisibility;
use Contingent\Application\Documents\ExportStudentFile;
use Contingent\Application\EducationForm\EducationFormProcessHandler;
use Contingent\Application\Enrollment\EnrollmentWriter;
use Contingent\Application\Expulsion\ExpulsionProcessHandler;
use Contingent\Application\FilesExport\QualifyContingentExportFileAuthority;
use Contingent\Application\Leave\LeaveProcessHandler;
use Contingent\Application\Ports\Files\AttachFile;
use Contingent\Application\Ports\Files\NamedFileReference;
use Contingent\Application\Ports\Files\ReplaceAttachments;
use Contingent\Application\Ports\Identity\AccountReader;
use Contingent\Application\Ports\Identity\CanonicalAccountResolver;
use Contingent\Application\Ports\Identity\ParentRelationshipReader;
use Contingent\Application\Ports\Moderation\SanctionProjectionSource;
use Contingent\Application\Ports\Platform\SettingsPort;
use Contingent\Application\Ports\School\SchoolPermissionReader;
use Contingent\Application\Promotion\PromotionProcessHandler;
use Contingent\Application\Relocation\ClassifyRelocation;
use Contingent\Application\Transfer\TransferProcessHandler;
use Contingent\Application\Vetting\VettingProcessHandler;
use Contingent\Contracts\ApprovedStaffFactReader;
use Contingent\Contracts\ApprovedStaffVerificationReader;
use Contingent\Contracts\AudienceContributionsPort;
use Contingent\Contracts\ClassGroupMembershipProcess;
use Contingent\Contracts\ClassTransferProcess;
use Contingent\Contracts\ContingentReportingCaptureChangesReader;
use Contingent\Contracts\ContingentSourceCheckpoints;
use Contingent\Contracts\CrisisStakeholderReader;
use Contingent\Contracts\EducationFormProcess;
use Contingent\Contracts\EnrollmentLeaveSnapshotReader;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\ExpulsionProcess;
use Contingent\Contracts\FilesExport\ContingentExportFilesPort;
use Contingent\Contracts\GovernmentContingentFactsReader;
use Contingent\Contracts\JournalStudentReader;
use Contingent\Contracts\LeaveProcess;
use Contingent\Contracts\PlatformBanStaffMembership;
use Contingent\Contracts\PreparedFileBinding;
use Contingent\Contracts\PrescreenPort;
use Contingent\Contracts\PromotionProcess;
use Contingent\Contracts\RelocationRouter;
use Contingent\Contracts\SanctionGate;
use Contingent\Contracts\SchoolMembershipReader;
use Contingent\Contracts\SchoolParticipantsReader;
use Contingent\Contracts\SchoolStudentReader;
use Contingent\Contracts\StudentEducationLifecycle;
use Contingent\Contracts\StudentFileExport;
use Contingent\Contracts\TeachingSanctionReader;
use Contingent\Contracts\TransferNotifier;
use Contingent\Contracts\TransferProcess;
use Contingent\Contracts\VettingProcess;
use Contingent\Domain\Fsm\AttestationMachine;
use Contingent\Domain\Fsm\ClassGroupMembershipMachine;
use Contingent\Domain\Fsm\ClassTransferMachine;
use Contingent\Domain\Fsm\EducationFormMachine;
use Contingent\Domain\Fsm\EnrollmentMachine;
use Contingent\Domain\Fsm\ExpulsionMachine;
use Contingent\Domain\Fsm\LeaveEpisodeMachine;
use Contingent\Domain\Fsm\LeaveMachine;
use Contingent\Domain\Fsm\MachineRegistry;
use Contingent\Domain\Fsm\PromotionMachine;
use Contingent\Domain\Fsm\PromotionState;
use Contingent\Domain\Fsm\TransferMachine;
use Contingent\Domain\Fsm\VettingMachine;
use Contingent\Domain\Models\ClassTransfer;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\PromotionFact;
use Contingent\Domain\Models\SanctionProjectionRecord;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffSanction;
use Contingent\Domain\Models\StaffVerification;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentExpulsion;
use Contingent\Domain\Models\StudentTransfer;
use Contingent\Infrastructure\ActiveStudentRosterEloquentReader;
use Contingent\Infrastructure\Audience\SchoolAudienceEloquentReader;
use Contingent\Infrastructure\Authorization\LocalSchoolPermissionReader;
use Contingent\Infrastructure\Clients\Files\HttpFilesAttachFile;
use Contingent\Infrastructure\Clients\Files\HttpFilesReplaceAttachments;
use Contingent\Infrastructure\Clients\Identity\HttpCanonicalAccountResolver;
use Contingent\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Contingent\Infrastructure\Clients\Identity\IdentityPrincipals;
use Contingent\Infrastructure\Clients\Moderation\HttpPrescreenPort;
use Contingent\Infrastructure\Clients\Moderation\HttpSanctionProjectionSource;
use Contingent\Infrastructure\Clients\Moderation\HttpTeachingSanctionLookup;
use Contingent\Infrastructure\Clients\Notifications\HttpNotificationIntent;
use Contingent\Infrastructure\Clients\Notifications\HttpTransferNotifier;
use Contingent\Infrastructure\CrisisStakeholderEloquentReader;
use Contingent\Infrastructure\Enrollment\EnrollmentCaptureLock;
use Contingent\Infrastructure\Enrollment\EnrollmentWriteGuard;
use Contingent\Infrastructure\Erasure\ContingentRetainHandler;
use Contingent\Infrastructure\Files\K2Binding;
use Contingent\Infrastructure\Files\StaffVerificationAttachable;
use Contingent\Infrastructure\Government\GovernmentContingentFactsEloquentReader;
use Contingent\Infrastructure\Identity\CanonicalAccountReader;
use Contingent\Infrastructure\Messaging\SanctionEventsConsumer;
use Contingent\Infrastructure\Messaging\SanctionEventsSubscription;
use Contingent\Infrastructure\Moderation\PlatformBanStaffMembershipWriter;
use Contingent\Infrastructure\Reporting\ClassRosterIntervalsEloquentReader;
use Contingent\Infrastructure\Reporting\ContingentAttendanceSourceFrontierEloquentReader;
use Contingent\Infrastructure\Reporting\ContingentReportingCaptureChangesEloquentReader;
use Contingent\Infrastructure\Reporting\DocumentCaptureLock;
use Contingent\Infrastructure\Reporting\EnrollmentLeaveSnapshotEloquentReader;
use Contingent\Infrastructure\Reporting\StaffCaptureLock;
use Contingent\Infrastructure\SchoolMembershipEloquentReader;
use Contingent\Infrastructure\SchoolOrg\ClassRosterAdapter;
use Contingent\Infrastructure\SchoolOrg\SchoolAudienceAdapter;
use Contingent\Infrastructure\SchoolOrg\SchoolMembershipAdapter;
use Contingent\Infrastructure\SchoolParticipantsEloquentReader;
use Contingent\Infrastructure\SchoolStudentEloquentReader;
use Contingent\Infrastructure\Settings\PolicySnapshotSettings;
use Contingent\Infrastructure\StudentEducationLifecycleReader;
use Contingent\Infrastructure\Tenancy\ContingentTenantSqlCarrierRule;
use Contingent\Infrastructure\Tenancy\ContingentTenantSqlExemption;
use Contingent\Infrastructure\Unavailable\Domain\UnavailableContingentExportFiles;
use Contingent\Infrastructure\Vetting\ApprovedStaffFactEloquentReader;
use Contingent\Infrastructure\Vetting\ApprovedStaffVerificationReaderImpl;
use Contingent\Presentation\Console\AuditStaffSanctionsCommand;
use Contingent\Presentation\Console\BootstrapSanctionProjectionCommand;
use Contingent\Presentation\Console\ExpirePrescreenHoldCommand;
use Contingent\Presentation\Console\ReconcileStaffSanctionsCommand;
use Contingent\Presentation\Console\RunTransitionDetectorsCommand;
use Contingent\Presentation\Internal\ActorContextHandlers;
use Contingent\Presentation\Internal\AudienceContributions;
use Contingent\Presentation\Internal\AudienceHandlers;
use Contingent\Presentation\Internal\EnrollmentHandlers;
use Contingent\Presentation\Internal\EnrollmentVerifyHandlers;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\NamedStateCarrier;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Outbox\InboxDeduplicator;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use LogicException;
use SchoolOrg\Contracts\ActiveStudentRoster;
use SchoolOrg\Contracts\ClassRosterIntervalsReader;
use SchoolOrg\Contracts\ContingentAttendanceSourceFrontierReader;
use SchoolOrg\Contracts\SchoolAudienceReader;
use SchoolOrg\Contracts\SchoolClassGroupReadPort;
use SchoolOrg\Contracts\SchoolWireHandlers;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class ContingentServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 2).'/../config/contingent.php', 'contingent');
        $this->app->bind(SanctionEventsSubscription::class, function ($app): SanctionEventsSubscription {
            // Relay discovery skips unavailable handlers without claiming or exhausting their deliveries.
            SanctionEventsSubscription::assertAvailable();

            return new SanctionEventsSubscription($app->make(SanctionEventsConsumer::class));
        });
        $this->app->bind(SanctionEventsConsumer::class, fn ($app) => new SanctionEventsConsumer(
            inbox: $app->make(InboxDeduplicator::class),
            memberships: new PlatformBanStaffMembershipWriter(sanctionEvents: true),
            tenant: $app->make(TenantContext::class),
        ));
        // operations of the school wire boundary served by Contingent (registry owned by SchoolOrg).
        $this->callAfterResolving(SchoolWireHandlers::BINDING, function (HandlerRegistry $handlers): void {
            $handlers->bind('school.actor_context.resolve', fn (OperationRequest $r): HandlerResult => $this->app->make(ActorContextHandlers::class)->resolve($r));
            $handlers->bind('school.audience.resolve', fn (OperationRequest $r): HandlerResult => $this->app->make(AudienceHandlers::class)->resolve($r));
            $handlers->bind('school.enrollment.verify', fn (OperationRequest $r): HandlerResult => $this->app->make(EnrollmentVerifyHandlers::class)->verify($r));
            $enrollment = fn (): EnrollmentHandlers => $this->app->make(EnrollmentHandlers::class);
            $handlers->bind('school.enrollment.activate', fn (OperationRequest $r): HandlerResult => $enrollment()->activate($r), fn (OperationRequest $r): string => $enrollment()->authorizeCommand($r), revalidate: fn (OperationRequest $r): string => $enrollment()->revalidateCommand($r));
        });
        $this->app->bind(PreparedFileBinding::class, K2Binding::class);
        $this->registerUnavailableAdapters();
        $this->app->bind(EnrollmentLeaveSnapshotReader::class, EnrollmentLeaveSnapshotEloquentReader::class);
        $this->app->bind(GovernmentContingentFactsReader::class, GovernmentContingentFactsEloquentReader::class);
        $this->app->bind(ContingentSourceCheckpoints::class, \Contingent\Infrastructure\Reporting\ContingentSourceCheckpoints::class);
        $this->app->bind(ContingentReportingCaptureChangesReader::class, ContingentReportingCaptureChangesEloquentReader::class);
        $this->app->bind(\Contingent\Contracts\ClassRosterIntervalsReader::class, ClassRosterIntervalsEloquentReader::class);
        $this->app->bind(ClassRosterIntervalsReader::class, ClassRosterAdapter::class);
        $this->app->bind(SchoolAudienceReader::class, SchoolAudienceAdapter::class);
        $this->app->bind(\SchoolOrg\Contracts\SchoolMembershipReader::class, SchoolMembershipAdapter::class);
        $this->app->bind(ContingentAttendanceSourceFrontierReader::class, ContingentAttendanceSourceFrontierEloquentReader::class);
        $this->app->bind(abstract: StudentEducationLifecycle::class, concrete: StudentEducationLifecycleReader::class);
        $this->app->scoped(abstract: ApprovedStaffVerificationReader::class, concrete: ApprovedStaffVerificationReaderImpl::class);
        $this->app->bind(abstract: ApprovedStaffFactReader::class, concrete: ApprovedStaffFactEloquentReader::class);
        $this->app->singleton(AudienceContributions::class);
        $this->app->alias(AudienceContributions::class, AudienceContributionsPort::class);
        $this->app->bind(abstract: PlatformBanStaffMembership::class, concrete: PlatformBanStaffMembershipWriter::class);
        $this->app->bind(abstract: JournalStudentReader::class, concrete: \Contingent\Infrastructure\JournalStudentReader::class);
        $this->app->bind(abstract: \Contingent\Contracts\SchoolAudienceReader::class, concrete: SchoolAudienceEloquentReader::class);
        $this->app->bind(abstract: ActiveStudentRoster::class, concrete: ActiveStudentRosterEloquentReader::class);
        $this->app->bind(abstract: EnrollmentService::class, concrete: EnrollmentWriter::class);
        $this->app->bind(abstract: LeaveProcess::class, concrete: LeaveProcessHandler::class);
        $this->app->bind(abstract: PromotionProcess::class, concrete: PromotionProcessHandler::class);
        $this->app->bind(abstract: EducationFormProcess::class, concrete: EducationFormProcessHandler::class);
        $this->app->bind(abstract: ClassGroupMembershipProcess::class, concrete: ClassGroupMembershipProcessHandler::class);
        $this->app->bind(abstract: ClassTransferProcess::class, concrete: ClassTransferProcessHandler::class);
        $this->app->bind(abstract: ExpulsionProcess::class, concrete: ExpulsionProcessHandler::class);
        $this->app->bind(abstract: TransferProcess::class, concrete: TransferProcessHandler::class);
        $this->app->bind(abstract: RelocationRouter::class, concrete: ClassifyRelocation::class);
        $this->app->bind(abstract: StudentFileExport::class, concrete: ExportStudentFile::class);
        $this->app->bind(abstract: VettingProcess::class, concrete: VettingProcessHandler::class);
        $this->app->bind(abstract: SchoolMembershipReader::class, concrete: SchoolMembershipEloquentReader::class);
        $this->app->alias(SchoolMembershipReader::class, 'Contingent\\Application\\Ports\\School\\SchoolMembershipReader');
        $this->app->bind(abstract: CrisisStakeholderReader::class, concrete: CrisisStakeholderEloquentReader::class);
        $this->app->bind(abstract: SchoolParticipantsReader::class, concrete: SchoolParticipantsEloquentReader::class);
        $this->app->bind(abstract: SchoolStudentReader::class, concrete: SchoolStudentEloquentReader::class);
        $this->app->bindIf(ContingentExportFilesPort::class, UnavailableContingentExportFiles::class);
        $this->app->scoped(QualifyContingentExportFileAuthority::class, QualifyContingentExportFileAuthority::class);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlCarrierPolicies::class)->rule(new ContingentTenantSqlCarrierRule);
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(static::class, 'idt_staff_sanctions');
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(static::class, 'idt_sanction_projection_runs');
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(static::class, 'idt_sanction_projection_records');
        $this->app->make(TenantSqlOwnerExemptions::class)->register(exemption: new ContingentTenantSqlExemption);
        $this->commands([
            AuditStaffSanctionsCommand::class,
            BootstrapSanctionProjectionCommand::class,
            ReconcileStaffSanctionsCommand::class,
            ExpirePrescreenHoldCommand::class,
            RunTransitionDetectorsCommand::class,
        ]);
        $machines = $this->app->make(StateMachineRegistrar::class);
        $machines->register(subjectType: 'expulsion', modelClass: StudentExpulsion::class, edges: $this->app->make(ExpulsionMachine::class)->transitions());
        $machines->register(subjectType: 'class_transfer', modelClass: ClassTransfer::class, edges: $this->app->make(ClassTransferMachine::class)->transitions());
        $machines->register(
            subjectType: 'class_group_membership',
            modelClass: $this->app->make(SchoolClassGroupReadPort::class)->classGroupMemberModelClass(),
            edges: $this->app->make(ClassGroupMembershipMachine::class)->transitions(),
            carrier: new NamedStateCarrier(
                fields: ['left_at'],
                read: fn (array $snapshot): string => $snapshot['left_at'] === null ? 'assigned' : 'unassigned',
                successorId: fn (mixed $result, string $currentId): string => is_string($result) ? $result : $currentId,
            ),
        );
        $machines->register(subjectType: 'transfer', modelClass: StudentTransfer::class, edges: $this->app->make(TransferMachine::class)->transitions());
        $machines->register(subjectType: 'leave', modelClass: SchoolEnrollment::class, edges: $this->app->make(LeaveMachine::class)->transitions(), carrier: new NamedStateCarrier(fields: ['status'], read: fn (array $snapshot): string => is_string($snapshot['status'] ?? null) ? $snapshot['status'] : ''));
        $machines->register(subjectType: 'leave_episode', modelClass: EnrollmentLeave::class, edges: $this->app->make(LeaveEpisodeMachine::class)->transitions(), carrier: new NamedStateCarrier(fields: ['ended_at'], read: fn (array $snapshot): string => ($snapshot['ended_at'] ?? null) === null ? 'open' : 'closed'));
        $machines->register(subjectType: 'promotion', modelClass: StudentEnrollment::class, edges: $this->app->make(PromotionMachine::class)->transitions(), carrier: new NamedStateCarrier(fields: ['is_active', 'left_reason', 'conditional_promotion'], read: fn (array $snapshot): string => $this->app->make(PromotionState::class)->read($snapshot), verify: fn (mixed $result, array $snapshot, string $target): bool => $this->app->make(PromotionState::class)->verify(subject: $snapshot, target: $target)));
        $machines->register(subjectType: 'education_form', modelClass: SchoolEnrollment::class, edges: $this->app->make(EducationFormMachine::class)->transitions(), carrier: new NamedStateCarrier(fields: ['education_form'], read: fn (array $snapshot): string => is_string($snapshot['education_form'] ?? null) ? $snapshot['education_form'] : ''));
        $machines->register(subjectType: 'attestation', modelClass: StudentEnrollment::class, edges: $this->app->make(AttestationMachine::class)->transitions(), carrier: new NamedStateCarrier(fields: ['is_active'], read: fn (array $snapshot): string => ($snapshot['is_active'] ?? false) ? 'attestation_active' : 'attestation_closed'));
        $machines->register(subjectType: 'vetting', modelClass: StaffVerification::class, edges: $this->app->make(VettingMachine::class)->transitions());
        $this->app->singleton(MachineRegistry::class);
        $machines->registerCreation(subjectType: 'transfer', edge: 'transfer.initiate', transitionFactory: fn () => $this->app->make(TransferMachine::class)->creation());

        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'idt_archive', handler: ContingentRetainHandler::class, models: [SchoolEnrollment::class, StudentEnrollment::class, SchoolStaff::class, EnrollmentLeave::class, StudentTransfer::class, StudentExpulsion::class, ClassTransfer::class, StaffVerification::class, EnrollmentOrder::class, EducationDocument::class, PromotionFact::class, StaffSanction::class, SanctionProjectionRecord::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён. ParentLink/Consent — contour identity (Identity module).');

        $attachments = $this->app->make(AttachmentRegistrar::class);
        $visibility = function () {
            ServiceCatalog::requireCapability('school.files.attachments');

            return $this->app->make(ContingentAttachmentVisibility::class);
        };
        $attachments->register(
            attachableType: EnrollmentOrder::class,
            visibility: $visibility,
            namedFileReferences: function (): array {
                ServiceCatalog::requireCapability('school.files.named_references');

                return EnrollmentOrder::query()
                    ->whereNotNull('file_id')
                    ->get(columns: ['id', 'file_id'])
                    ->map(function (EnrollmentOrder $order): NamedFileReference {
                        $orderId = $order->getKey();
                        $fileId = $order->getAttribute(key: 'file_id');

                        if (! is_string($orderId) || ! is_string($fileId)) {
                            throw new LogicException('Именованная ссылка приказа должна содержать UUID приказа и файла.');
                        }

                        return new NamedFileReference(
                            attachableType: EnrollmentOrder::class,
                            attachableId: $orderId,
                            fileId: $fileId,
                        );
                    })
                    ->all();
            },
        );
        $attachments->register(attachableType: EducationDocument::class, visibility: $visibility);
        $attachments->register(
            attachableType: StaffVerification::class,
            visibility: function () {
                ServiceCatalog::requireCapability('school.files.attachments');

                return $this->app->make(StaffVerificationAttachable::class);
            },
        );

        $this->app->make(StateMachineRegistrar::class)->registerCreation(subjectType: 'enrollment', edge: 'enrollment.activate', transitionFactory: fn () => $this->app->make(EnrollmentMachine::class)->transition());
        $machines->registerCreation(subjectType: 'leave_episode', edge: 'leave.open_episode', transitionFactory: fn () => $this->app->make(LeaveEpisodeMachine::class)->creation());
        $machines->registerCreation(subjectType: 'attestation', edge: 'form.attestation_open', transitionFactory: fn () => $this->app->make(AttestationMachine::class)->creation());
        $machines->registerCreation(subjectType: 'expulsion', edge: 'expulsion.request', transitionFactory: fn () => $this->app->make(ExpulsionMachine::class)->creation());
        $machines->registerCreation(subjectType: 'class_transfer', edge: 'class_transfer.request', transitionFactory: fn () => $this->app->make(ClassTransferMachine::class)->creation());
        $machines->registerCreation(subjectType: 'class_assignment', edge: 'class_transfer.assign', transitionFactory: fn () => $this->app->make(ClassTransferMachine::class)->assignment());
        $machines->registerCreation(subjectType: 'class_group_membership', edge: 'class_transfer.assign_group', transitionFactory: fn () => $this->app->make(ClassGroupMembershipMachine::class)->creation());
        $machines->registerCreation(subjectType: 'vetting', edge: 'vetting.submit', transitionFactory: fn () => $this->app->make(VettingMachine::class)->creation());
        $machines->registerCreation(subjectType: 'vetting', edge: 'vetting.fast_track_from_existing', transitionFactory: fn () => $this->app->make(VettingMachine::class)->fastTrackCreation());
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->bindEnrollmentWriteGuard(connection: $event->connection);
        });
        $modulePath = dirname(__DIR__, 3);

        // the module's console commands and schedules belong to the school service (as Platform's do in its own).
        if (is_file($modulePath.'/routes/console.php')) {
            require $modulePath.'/routes/console.php';
        }
        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }

    private function bindEnrollmentWriteGuard(Connection $connection): void
    {
        $connection->beforeExecuting(fn (string $sql, array $bindings) => $this->app->make(DocumentCaptureLock::class)->check($sql, $bindings, $connection));
        $connection->beforeExecuting(fn (string $sql, array $bindings) => $this->app->make(StaffCaptureLock::class)->check($sql, $bindings, $connection));
        $connection->beforeExecuting(fn (string $sql, array $bindings) => $this->app->make(EnrollmentCaptureLock::class)->check($sql, $bindings, $connection));
        $connection->beforeExecuting(fn (string $sql) => $this->app->make(EnrollmentWriteGuard::class)->check($sql));
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(AccountReader::class, CanonicalAccountReader::class);
        $this->app->bind(ParentRelationshipReader::class, fn (): ParentRelationshipReader => new HttpParentRelationshipReader($this->identityParentClient(), $this->identityParentContext()));
        $this->app->bind(SchoolPermissionReader::class, LocalSchoolPermissionReader::class);
        $this->app->bind(AttachFile::class, fn (): AttachFile => new HttpFilesAttachFile($this->filesClient(), $this->filesContext()));
        $this->app->bind(ReplaceAttachments::class, fn (): ReplaceAttachments => new HttpFilesReplaceAttachments($this->filesClient(), $this->filesContext()));
        $this->app->bind(CanonicalAccountResolver::class, HttpCanonicalAccountResolver::class);
        $this->app->scoped(IdentityPrincipals::class, fn (): IdentityPrincipals => new IdentityPrincipals($this->identityParentClient()));
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(PrescreenPort::class, fn (): PrescreenPort => new HttpPrescreenPort($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(SanctionGate::class, fn (): HttpTeachingSanctionLookup => new HttpTeachingSanctionLookup($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(TeachingSanctionReader::class, fn (): HttpTeachingSanctionLookup => new HttpTeachingSanctionLookup($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(SanctionProjectionSource::class, fn () => new HttpSanctionProjectionSource($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(TransferNotifier::class, function (): HttpTransferNotifier {
            $intents = new HttpNotificationIntent($this->notificationsClient(), static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'notifications', 'id' => null, 'purpose' => $purpose]));

            return new HttpTransferNotifier($intents->submit(...));
        });
    }

    private function filesClient(): WireClient
    {
        $secret = getenv('SCHOOL_FILES_CREDENTIAL');
        $url = getenv('SCHOOL_FILES_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('school.files', 'files', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('school', 'files', $url, $secret, $testing));
    }

    /** wire client of the notifications owner (SCHOOL_NOTIFICATIONS_URL/_CREDENTIAL); an unset endpoint fails closed. */
    private function notificationsClient(): WireClient
    {
        $secret = getenv('SCHOOL_NOTIFICATIONS_CREDENTIAL');
        $url = getenv('SCHOOL_NOTIFICATIONS_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('school.notifications', 'notifications', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('school', 'notifications', $url, $secret, $testing));
    }

    /** wire client of the moderation owner (SCHOOL_MODERATION_URL/_CREDENTIAL); an unset endpoint fails closed. */
    private function moderationClient(): WireClient
    {
        $secret = getenv('SCHOOL_MODERATION_CREDENTIAL');
        $url = getenv('SCHOOL_MODERATION_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('school.moderation', 'moderation', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('school', 'moderation', $url, $secret, $testing));
    }

    /** @return \Closure(string, ?string): CallContext */
    private function moderationContext(): \Closure
    {
        return static fn (string $purpose, ?string $schoolId): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'moderation', 'id' => $schoolId, 'purpose' => $purpose]);
    }

    /** @return \Closure(string): CallContext */
    private function filesContext(): \Closure
    {
        return fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'files', 'id' => null, 'purpose' => $purpose]);
    }

    /** wire client of the identity owner (SCHOOL_IDENTITY_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function identityParentClient(): WireClient
    {
        $secret = getenv('SCHOOL_IDENTITY_CREDENTIAL');
        $url = getenv('SCHOOL_IDENTITY_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('school.identity', 'identity', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('i', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('school', 'identity', $url, $secret, $testing));
    }

    /** @return \Closure(string): CallContext */
    private function identityParentContext(): \Closure
    {
        return static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose]);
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
}
