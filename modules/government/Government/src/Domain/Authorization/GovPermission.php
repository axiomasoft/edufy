<?php

declare(strict_types=1);

namespace Government\Domain\Authorization;

enum GovPermission: string
{
    case SchoolsDashboardView = 'schools.dashboard.view';
    case SchoolsDirectoryView = 'schools.directory.view';
    case StatsView = 'stats.view';
    case ContingentView = 'contingent.view';
    case ExportsGenerate = 'exports.generate';
}
