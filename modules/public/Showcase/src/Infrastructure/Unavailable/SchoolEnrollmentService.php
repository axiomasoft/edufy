<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Showcase\Application\Ports\School\EnrollmentData;
use Showcase\Application\Ports\School\EnrollmentService;

/** A2.5: school capability is not available in the public service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolEnrollmentService implements EnrollmentService
{
    public function activate(
        string $studentId,
        string $schoolId,
        string $educationForm,
        string $enrolledAt,
        string $actorId,
        ?string $classId = null,
        ?string $entryOrderId = null,
    ): EnrollmentData {
        throw new CapabilityUnavailable('public.school.enrollment_service.activate', 'school', 'pending:public.school.enrollment_service.activate');
    }

    public function closeSchoolEpisode(string $enrollmentId, string $leftAt, string $exitBasis, ?string $exitOrderId = null): void
    {
        throw new CapabilityUnavailable('public.school.enrollment_service.closeSchoolEpisode', 'school', 'pending:public.school.enrollment_service.closeSchoolEpisode');
    }

    public function openSchoolEpisode(string $studentId, string $schoolId, string $educationForm, string $enrolledAt, string $entryBasis, ?string $entryOrderId = null): string
    {
        throw new CapabilityUnavailable('public.school.enrollment_service.openSchoolEpisode', 'school', 'pending:public.school.enrollment_service.openSchoolEpisode');
    }

    public function markSchoolStatus(string $enrollmentId, string $status): void
    {
        throw new CapabilityUnavailable('public.school.enrollment_service.markSchoolStatus', 'school', 'pending:public.school.enrollment_service.markSchoolStatus');
    }

    public function closeClassEnrollment(string $classEnrollmentId, string $leftAt, string $leftReason, ?string $exitOrderId = null): void
    {
        throw new CapabilityUnavailable('public.school.enrollment_service.closeClassEnrollment', 'school', 'pending:public.school.enrollment_service.closeClassEnrollment');
    }

    public function openClassEnrollment(string $studentId, string $schoolId, string $classId, string $enrolledAt, bool $conditionalPromotion = false, ?string $entryOrderId = null): string
    {
        throw new CapabilityUnavailable('public.school.enrollment_service.openClassEnrollment', 'school', 'pending:public.school.enrollment_service.openClassEnrollment');
    }

    public function openLeaveEpisode(string $enrollmentId, string $startsAt, ?string $plannedUntil, string $actorId, ?string $reason = null): string
    {
        throw new CapabilityUnavailable('public.school.enrollment_service.openLeaveEpisode', 'school', 'pending:public.school.enrollment_service.openLeaveEpisode');
    }

    public function extendLeaveEpisode(string $leaveId, string $plannedUntil): void
    {
        throw new CapabilityUnavailable('public.school.enrollment_service.extendLeaveEpisode', 'school', 'pending:public.school.enrollment_service.extendLeaveEpisode');
    }

    public function closeLeaveEpisode(string $leaveId, string $endedAt): void
    {
        throw new CapabilityUnavailable('public.school.enrollment_service.closeLeaveEpisode', 'school', 'pending:public.school.enrollment_service.closeLeaveEpisode');
    }

    public function changeEducationForm(string $enrollmentId, string $educationForm): void
    {
        throw new CapabilityUnavailable('public.school.enrollment_service.changeEducationForm', 'school', 'pending:public.school.enrollment_service.changeEducationForm');
    }
}
