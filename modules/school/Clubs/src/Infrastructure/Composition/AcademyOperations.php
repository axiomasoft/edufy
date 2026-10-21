<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Composition;

use Clubs\Application\Materialization\MaterializeClubSessionsJob;
use Clubs\Application\Membership\ClubMembershipWriter;
use Clubs\Application\Overlap\LessonOverlapCheck;
use Clubs\Application\Sessions\CreateAdHocSession;
use Clubs\Application\Sessions\MarkAttendance;
use Clubs\Application\Vetting\ClubVettingProcessHandler;
use Clubs\Contracts\ClubAttendanceWriter;
use Clubs\Contracts\ClubMembershipService;
use Clubs\Contracts\ClubVettingProcess;
use Clubs\Infrastructure\Listeners\SchoolEnrollmentClosedListener;

final class AcademyOperations
{
    /** Resolution admission covers exact pending targets; branch helpers stay constructible. */
    public static function pending(): array
    {
        return [
            ClubMembershipService::class => 'school.membership.execute',
            ClubMembershipWriter::class => 'school.membership.execute',
            ClubVettingProcess::class => 'school.vetting.execute',
            ClubVettingProcessHandler::class => 'school.vetting.execute',
            MaterializeClubSessionsJob::class => 'school.sessions.materialize',
            CreateAdHocSession::class => 'school.sessions.ad_hoc',
            ClubAttendanceWriter::class => 'school.sessions.attendance',
            MarkAttendance::class => 'school.sessions.attendance',
            LessonOverlapCheck::class => 'school.sessions.lesson_overlap',
            SchoolEnrollmentClosedListener::class => 'school.events.school_enrollment_closed',
        ];
    }
}
