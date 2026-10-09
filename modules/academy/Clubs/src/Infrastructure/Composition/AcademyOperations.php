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
            ClubMembershipService::class => 'academy.membership.execute',
            ClubMembershipWriter::class => 'academy.membership.execute',
            ClubVettingProcess::class => 'academy.vetting.execute',
            ClubVettingProcessHandler::class => 'academy.vetting.execute',
            MaterializeClubSessionsJob::class => 'academy.sessions.materialize',
            CreateAdHocSession::class => 'academy.sessions.ad_hoc',
            ClubAttendanceWriter::class => 'academy.sessions.attendance',
            MarkAttendance::class => 'academy.sessions.attendance',
            LessonOverlapCheck::class => 'academy.sessions.lesson_overlap',
            SchoolEnrollmentClosedListener::class => 'academy.events.school_enrollment_closed',
        ];
    }
}
