<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/EnrollmentService (owner: school); disposition pending:C1.1 (A2.5). */
interface EnrollmentService
{
    public function activate(
        string $studentId,
        string $schoolId,
        string $educationForm,
        string $enrolledAt,
        string $actorId,
        ?string $classId = null,
        ?string $entryOrderId = null,
    ): EnrollmentData;

    public function closeSchoolEpisode(string $enrollmentId, string $leftAt, string $exitBasis, ?string $exitOrderId = null): void;

    public function openSchoolEpisode(string $studentId, string $schoolId, string $educationForm, string $enrolledAt, string $entryBasis, ?string $entryOrderId = null): string;

    public function markSchoolStatus(string $enrollmentId, string $status): void;

    public function closeClassEnrollment(string $classEnrollmentId, string $leftAt, string $leftReason, ?string $exitOrderId = null): void;

    public function openClassEnrollment(string $studentId, string $schoolId, string $classId, string $enrolledAt, bool $conditionalPromotion = false, ?string $entryOrderId = null): string;

    public function openLeaveEpisode(string $enrollmentId, string $startsAt, ?string $plannedUntil, string $actorId, ?string $reason = null): string;

    public function extendLeaveEpisode(string $leaveId, string $plannedUntil): void;

    public function closeLeaveEpisode(string $leaveId, string $endedAt): void;

    public function changeEducationForm(string $enrollmentId, string $educationForm): void;
}
