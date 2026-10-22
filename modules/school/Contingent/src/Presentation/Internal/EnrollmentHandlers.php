<?php

declare(strict_types=1);

namespace Contingent\Presentation\Internal;

use Contingent\Contracts\EnrollmentService;
use Contingent\Domain\Models\SchoolStaff;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * school.enrollment.activate over EnrollmentService::activate (consumer: public Showcase). The payload school is the
 * scope school; the named enrollment edge keeps judging the acting user, the service binding grants nothing else.
 */
final readonly class EnrollmentHandlers
{
    public function __construct(private SchoolWireScope $scope, private EnrollmentService $enrollments) {}

    public function authorizeCommand(OperationRequest $request): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('School wire commands require no caller transaction.');
        }

        return $this->revalidateCommand($request);
    }

    /**
     * Local state only, no IO: also answers a retained replay, so a replay after the acting user lost the current
     * admin/secretary staff row is refused instead of disclosing the stored success. The first-call decision stays
     * with CanEnrollStudent (same positions); the full policy (Identity parent links) is never read under a lock.
     */
    public function revalidateCommand(OperationRequest $request): string
    {
        $schoolId = $request->payload['school_id'] ?? null;
        $this->scope->assertSchool($request, $schoolId);
        $actor = $request->payload['actor_id'] ?? null;
        if (is_string($schoolId) && is_string($actor) && Str::isUuid($schoolId) && Str::isUuid($actor) && ! $this->holdsEnrollmentPosition($actor, $schoolId)) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/payload/actor_id', 'reason' => 'school.enrollment_policy_denied']]);
        }

        return 'service:'.$request->caller->service;
    }

    private function holdsEnrollmentPosition(string $actor, string $schoolId): bool
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), static fn (): bool => SchoolStaff::query()
            ->where('user_id', $actor)->where('school_id', $schoolId)->where('is_active', true)
            ->get(['position'])
            ->contains(static fn (SchoolStaff $row): bool => in_array(strtolower((string) $row->position), ['admin', 'secretary'], true)));
    }

    public function activate(OperationRequest $request): HandlerResult
    {
        $schoolId = $request->payload['school_id'] ?? null;
        if (! is_string($schoolId) || $request->scope['owner'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
        $this->scope->assertSchool($request, $schoolId);
        $student = $this->uuid($request, 'student_id', required: true);
        $actor = $this->uuid($request, 'actor_id', required: true);
        $class = $this->uuid($request, 'class_id');
        $order = $this->uuid($request, 'entry_order_id');
        $form = $request->payload['education_form'] ?? null;
        $enrolledAt = $request->payload['enrolled_at'] ?? null;
        $date = is_string($enrolledAt) ? DateTimeImmutable::createFromFormat('!Y-m-d', $enrolledAt) : false;
        if (! is_string($form) || $form === '' || $date === false || $date->format('Y-m-d') !== $enrolledAt) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload', 'reason' => 'school.enrollment_form_and_date']]);
        }

        return $this->scope->run($request, function () use ($student, $schoolId, $form, $enrolledAt, $actor, $class, $order): HandlerResult {
            $data = $this->enrollments->activate($student, $schoolId, $form, $enrolledAt, $actor, $class, $order);

            return new HandlerResult(['result' => [
                'enrollment_id' => $data->enrollmentId,
                'student_id' => $data->studentId,
                'school_id' => $data->schoolId,
                'education_form' => $data->educationForm,
                'entry_basis' => $data->entryBasis,
                'enrolled_at' => $data->enrolledAt,
                'class_enrollment_id' => $data->classEnrollmentId,
            ]]);
        });
    }

    private function uuid(OperationRequest $request, string $key, bool $required = false): ?string
    {
        $value = $request->payload[$key] ?? null;
        if ($value === null && ! $required) {
            return null;
        }
        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/'.$key, 'reason' => 'school.uuid_required']]);
        }

        return $value;
    }
}
