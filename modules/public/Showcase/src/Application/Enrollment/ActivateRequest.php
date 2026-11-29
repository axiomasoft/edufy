<?php

declare(strict_types=1);

namespace Showcase\Application\Enrollment;

use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Showcase\Application\Ports\School\EnrollmentService;
use Showcase\Application\ShowcaseWriter;

final readonly class ActivateRequest
{
    public function __construct(
        private EnrollmentService $enrollments,
        private ShowcaseWriter $writer,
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

        $custody = $this->writer->beginActivation(
            requestId: $requestId,
            computeInputDigest: static fn (string $schoolId): string => self::computeInputDigest(
                schoolId: $schoolId,
                studentId: $studentId,
                educationForm: $educationForm,
                enrolledAt: $enrolledAt,
                actorId: $actorId,
                classId: $classId,
                entryOrderId: $entryOrderId,
            ),
        );

        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Activation requires no enclosing transaction.');
        }

        $enrollment = $this->enrollments->activate(
            studentId: $studentId,
            schoolId: $custody['school_id'],
            educationForm: $educationForm,
            enrolledAt: $enrolledAt,
            actorId: $actorId,
            classId: $classId,
            entryOrderId: $entryOrderId,
            operationId: $custody['operation_id'],
        );

        $this->writer->finalizeActivation(
            requestId: $requestId,
            enrollmentId: $enrollment->enrollmentId,
            actorId: $actorId,
            expectedSchoolId: $custody['school_id'],
            expectedOperationId: $custody['operation_id'],
        );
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
