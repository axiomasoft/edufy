<?php

declare(strict_types=1);

namespace Showcase\Application\Enrollment;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Showcase\Application\Ports\School\SchoolMembershipReader;
use Showcase\Contracts\ShowcaseWriter;
use Showcase\Domain\Models\EnrollmentRequest;

final class ApproveRequest
{
    /** @var array{request_id: string, school_id: string, actor_id: string, allowed: bool}|null */
    private ?array $authorization = null;

    /** @param Closure(): SchoolMembershipReader $memberships */
    public function __construct(
        private readonly ShowcaseWriter $writer,
        private readonly Closure $memberships,
    ) {}

    public function execute(
        string $requestId,
        string $actorId,
        ?string $paidServiceRef = null,
        ?string $studentId = null,
        ?string $educationForm = null,
        ?string $enrolledAt = null,
        ?string $classId = null,
        ?string $entryOrderId = null,
    ): void {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Approval requires no enclosing transaction.');
        }
        ServiceCatalog::requireCapability('public.showcase.state_machine_execution');
        ServiceCatalog::requireCapability('public.showcase.enrollment_authorization');

        if ($paidServiceRef !== null && preg_match('/\A[a-z][a-z0-9_.-]{0,63}:[a-zA-Z0-9_.:-]{1,120}\z/', $paidServiceRef) !== 1) {
            throw new InvalidArgumentException('Paid service must be a canonical Commerz sellable reference.');
        }
        if (($studentId !== null || $educationForm !== null || $enrolledAt !== null || $classId !== null || $entryOrderId !== null)
            && ($studentId === null || $educationForm === null || $enrolledAt === null)) {
            throw new InvalidArgumentException('Activation requires a student, education form and enrollment date.');
        }
        foreach ([$studentId, $actorId, $classId, $entryOrderId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Activation identifiers must be UUIDs.');
            }
        }

        $arguments = $studentId === null ? null : compact('requestId', 'studentId', 'educationForm', 'enrolledAt', 'actorId', 'classId', 'entryOrderId');
        $request = EnrollmentRequest::query()->whereKey($requestId)->sole();
        if ($studentId !== null && $request->student_user_id !== null && $studentId !== $request->student_user_id) {
            throw new InvalidArgumentException('Activation must use the student linked to the enrollment request.');
        }
        $schoolId = $request->school_id;
        $membership = ($this->memberships)()->inSchool($actorId, $schoolId);
        $allowed = array_intersect($membership->positions, ['admin', 'secretary', 'director']) !== [];
        $this->authorization = ['request_id' => $requestId, 'school_id' => $schoolId, 'actor_id' => $actorId, 'allowed' => $allowed];

        try {
            DB::transaction(function () use ($requestId, $schoolId, $actorId, $paidServiceRef, $arguments): void {
                $this->writer->approve(requestId: $requestId, actorId: $actorId);
                DB::table('shw_enrollment_order_sagas')->where(['enrollment_request_id' => $requestId, 'scope_id' => $schoolId])
                    ->update([
                        'paid_service_ref' => $paidServiceRef,
                        // The separate activation entry point supplies and pins the input for a two-argument approval.
                        'activation_input' => $arguments === null ? null : json_encode($arguments, JSON_THROW_ON_ERROR),
                    ]);
                if ($arguments !== null) {
                    DB::afterCommit(static fn () => app(TenantContext::class)->runFor(
                        new TenantKey('school', $schoolId), static fn () => app(ActivateRequest::class)->execute(...$arguments),
                    ));
                }
            });
        } finally {
            $this->authorization = null;
        }
    }

    /** Re-check that the decision made before SQL locks belongs to the locked request. */
    public function preparedAuthorization(?string $actorId, string $requestId, string $schoolId): ?bool
    {
        $decision = $this->authorization;
        if ($decision === null || $decision['request_id'] !== $requestId
            || $decision['school_id'] !== $schoolId || $decision['actor_id'] !== $actorId) {
            return null;
        }

        return $decision['allowed'];
    }

    /** Invoked by the registered approval transition while it owns the request lock. */
    public static function pinSaga(string $requestId, string $schoolId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Approval custody must be written inside the approval transaction.');
        }
        DB::table('shw_enrollment_order_sagas')->insert([
            'enrollment_request_id' => $requestId,
            'scope_id' => $schoolId,
            'folder_operation_id' => (string) Str::uuid7(),
            'activation_operation_id' => (string) Str::uuid7(),
            'order_operation_id' => (string) Str::uuid7(),
            'invoice_operation_id' => (string) Str::uuid7(),
            'status' => 'approved',
        ]);
    }
}
