<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Registry;

use Illuminate\Support\Facades\DB;
use LogicException;

/** SchoolOrg internal primitive. No source session, historical read API or new permission. */
final readonly class RegistryCapture
{
    public function capture(): RegistryCaptureCut
    {
        $row = DB::selectOne(<<<'SQL'
SELECT epoch::text, cursor::text,
    last_transaction = pg_current_xact_id_if_assigned() AS uncommitted
FROM school.org_school_capture_epoch WHERE singleton
SQL);
        if ($row === null || $row->uncommitted) {
            throw new LogicException('School registry capture cut is unavailable or uncommitted');
        }

        return new RegistryCaptureCut($row->epoch, $row->cursor);
    }
}
