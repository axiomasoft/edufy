<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Reporting;

use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Domain\Registry\RegistryCapture;

final readonly class LocalReportingCapture implements ReportingCapture
{
    public function lockBeforeMutation(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('School reporting capture requires an active local transaction');
        }
        if (DB::selectOne('SELECT singleton FROM school.org_school_capture_epoch WHERE singleton FOR UPDATE') === null) {
            throw new LogicException('School reporting capture epoch is unavailable');
        }
    }

    public function capture(): ReportingCaptureCut
    {
        $cut = (new RegistryCapture)->capture();

        return new ReportingCaptureCut($cut->epoch, $cut->cursor);
    }
}
