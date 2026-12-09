<?php

declare(strict_types=1);

namespace Showcase\Application\Enrollment;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\CarrierScope;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Showcase\Application\Crm\EnrollmentVaultSynchronizer;
use Showcase\Application\Ports\School\EnrollmentService;
use Showcase\Application\ShowcaseWriter;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Models\EnrollmentRequest;
use Throwable;

final readonly class ActivateRequest
{
    public const string EVENT = 'showcase.enrollment.activated';

    /** @param EnrollmentService|Closure(): EnrollmentService $enrollments */
    public function __construct(
        private EnrollmentService|Closure $enrollments,
        private ShowcaseWriter $writer,
        private EnrollmentVaultSynchronizer $vault,
        private TenantContext $tenant,
    ) {}

    public function execute(
        string $requestId,
        string $studentId,
        string $educationForm,
        string $enrolledAt,
        string $actorId,
        ?string $classId = null,
        ?string $entryOrderId = null,
    ): void {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Activation requires no enclosing transaction.');
        }

        foreach ([$requestId, $studentId, $actorId, $classId, $entryOrderId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new CapabilityUnavailable('public.school.enrollment_service.activate', 'school', 'wire:invalid:not_applied');
            }
        }

        $arguments = compact('requestId', 'studentId', 'educationForm', 'enrolledAt', 'actorId', 'classId', 'entryOrderId');
        $custody = DB::transaction(function () use ($arguments): ?array {
            $request = EnrollmentRequest::query()->whereKey($arguments['requestId'])->lockForUpdate()->firstOrFail();
            $saga = DB::table('shw_enrollment_order_sagas')->where([
                'enrollment_request_id' => $request->id, 'scope_id' => $request->school_id,
            ]);
            $row = $saga->first();
            $digest = self::computeInputDigest(
                $request->school_id, $arguments['studentId'], $arguments['educationForm'], $arguments['enrolledAt'],
                $arguments['actorId'], $arguments['classId'], $arguments['entryOrderId'],
            );
            if ($row === null) {
                // Older approved requests retain their original SchoolOrg activation custody.
                return $this->writer->beginActivation($request->id, static fn (): string => $digest);
            }
            if ($request->activation_input_digest !== null && ! hash_equals($request->activation_input_digest, $digest)) {
                throw new LogicException('Activation payload conflicts with retained activation custody.');
            }
            if ($row->activation_input !== null) {
                $saved = json_decode($row->activation_input, true, flags: JSON_THROW_ON_ERROR);
                if ($saved != $arguments) {
                    throw new LogicException('Activation payload conflicts with retained activation custody.');
                }
            }
            if ($request->status === EnrollmentRequestStatus::Enrolled && $row->status === 'activated') {
                return null;
            }
            if ($request->status !== EnrollmentRequestStatus::Approved) {
                throw new LogicException('Only approved enrollment requests can be activated.');
            }
            if ($request->student_user_id !== null && $request->student_user_id !== $arguments['studentId']) {
                throw new LogicException('Activation must use the student linked to the enrollment request.');
            }
            if ($request->activation_operation_id === null) {
                $this->writer->transitionAction('begin_activation', ['id' => $request->id, 'school_id' => $request->school_id], [
                    'activation_operation_id' => $row->activation_operation_id,
                    'activation_input_digest' => $digest,
                    'activation_started_at' => now(),
                ]);
                $saga->update(['activation_input' => json_encode($arguments, JSON_THROW_ON_ERROR)]);
            } elseif ($request->activation_operation_id !== $row->activation_operation_id) {
                throw new LogicException('Activation operation conflicts with the approved saga.');
            }

            return [
                'school_id' => $request->school_id,
                'operation_id' => $row->activation_operation_id,
                'folder_operation_id' => $row->folder_operation_id,
            ];
        });

        if ($custody === null) {
            return;
        }
        if (isset($custody['folder_operation_id'])) {
            $this->vault->ensureFolder($custody['school_id'], $requestId, $custody['folder_operation_id'], $actorId);
        }

        $enrollments = $this->enrollments instanceof Closure ? ($this->enrollments)() : $this->enrollments;
        $enrollment = $enrollments->activate(
            studentId: $studentId,
            schoolId: $custody['school_id'],
            educationForm: $educationForm,
            enrolledAt: $enrolledAt,
            actorId: $actorId,
            classId: $classId,
            entryOrderId: $entryOrderId,
            operationId: $custody['operation_id'],
        );

        $this->finalizeActivation($requestId, $enrollment->enrollmentId, $studentId, $actorId, $custody['school_id'], $custody['operation_id']);
    }

    public function resumePending(): void
    {
        $pending = DB::table('shw_enrollment_order_sagas')->where('status', 'approved')->whereNotNull('activation_input');
        foreach ($pending->lazyById(column: 'enrollment_request_id') as $row) {
            try {
                $this->tenant->runFor(new TenantKey('school', $row->scope_id), function () use ($row): void {
                    $status = EnrollmentRequest::query()->whereKey($row->enrollment_request_id)->first()?->status;
                    if ($status !== EnrollmentRequestStatus::Approved) {
                        if ($status !== EnrollmentRequestStatus::Enrolled) {
                            DB::table('shw_enrollment_order_sagas')->where('enrollment_request_id', $row->enrollment_request_id)
                                ->where('status', 'approved')->update(['status' => 'cancelled', 'activation_input' => null]);
                        }

                        return;
                    }
                    $this->execute(...json_decode($row->activation_input, true, flags: JSON_THROW_ON_ERROR));
                });
            } catch (Throwable $failure) {
                report($failure);
            }
        }
    }

    private function finalizeActivation(
        string $requestId,
        string $enrollmentId,
        string $studentId,
        string $actorId,
        string $schoolId,
        string $operationId,
    ): void {
        DB::transaction(function () use ($requestId, $enrollmentId, $studentId, $actorId, $schoolId, $operationId): void {
            $this->writer->finalizeActivation($requestId, $enrollmentId, $actorId, $schoolId, $operationId);
            $saga = DB::table('shw_enrollment_order_sagas')->where(['enrollment_request_id' => $requestId, 'scope_id' => $schoolId]);
            $row = $saga->lockForUpdate()->first();
            if ($row === null || $row->status === 'activated') {
                return;
            }
            if ($row->vault_folder_node_id === null || $row->activation_operation_id !== $operationId) {
                throw new LogicException('Activation finalization requires the pinned vault folder and activation operation.');
            }

            $payload = [
                'enrollment_request_id' => $requestId,
                'enrollment_id' => $enrollmentId,
                'school_id' => $schoolId,
                'student_id' => $studentId,
                'vault_folder_node_id' => $row->vault_folder_node_id,
                'paid_service_ref' => $row->paid_service_ref,
                'order_operation_id' => $row->order_operation_id,
                'invoice_operation_id' => $row->invoice_operation_id,
            ];
            DB::table('carrier_outbox')->insert(CarrierScope::columns(new TenantKey('school', $schoolId)) + [
                'id' => (string) Str::uuid7(),
                'name' => self::EVENT,
                'schema_version' => 1,
                'owner_module' => 'Showcase',
                'actor_type' => 'user',
                'actor_id' => $actorId,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'occurred_at' => now(),
                'next_attempt_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $saga->update(['status' => 'activated', 'activation_input' => null]);
        });
    }

    private static function computeInputDigest(
        string $schoolId,
        string $studentId,
        string $educationForm,
        string $enrolledAt,
        string $actorId,
        ?string $classId,
        ?string $entryOrderId,
    ): string {
        $canonical = json_encode([
            'actor_id' => $actorId,
            'class_id' => $classId,
            'education_form' => $educationForm,
            'enrolled_at' => $enrolledAt,
            'entry_order_id' => $entryOrderId,
            'school_id' => $schoolId,
            'student_id' => $studentId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $canonical);
    }
}
