<?php

declare(strict_types=1);

namespace Analytics\Domain\Enums;

/** Dataset category served by school facts readers. */
enum FactDatasetKind: string
{
    case DailyDashboard = 'daily_dashboard';
    case AcademicYear = 'academic_year';
    case ContingentCounts = 'contingent_counts';
    case ReportCounts = 'report_counts';
}
