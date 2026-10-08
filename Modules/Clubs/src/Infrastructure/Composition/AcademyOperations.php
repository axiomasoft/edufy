<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Composition;

final class AcademyOperations
{
    /** Resolution admission covers exact pending targets; branch helpers stay constructible. */
    public static function pending(): array
    {
        return [
            \Clubs\Contracts\ClubMembershipService::class => 'academy.membership.execute',
            \Clubs\Application\Membership\ClubMembershipWriter::class => 'academy.membership.execute',
            \Clubs\Contracts\ClubVettingProcess::class => 'academy.vetting.execute',
            \Clubs\Application\Vetting\ClubVettingProcessHandler::class => 'academy.vetting.execute',
            \Clubs\Application\Materialization\MaterializeClubSessionsJob::class => 'academy.sessions.materialize',
            \Clubs\Application\Sessions\CreateAdHocSession::class => 'academy.sessions.ad_hoc',
            \Clubs\Contracts\ClubAttendanceWriter::class => 'academy.sessions.attendance',
            \Clubs\Application\Sessions\MarkAttendance::class => 'academy.sessions.attendance',
            \Clubs\Application\Overlap\LessonOverlapCheck::class => 'academy.sessions.lesson_overlap',
            \Clubs\Infrastructure\Listeners\SchoolEnrollmentClosedListener::class => 'academy.events.school_enrollment_closed',
        ];
    }
}
