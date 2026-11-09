<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Reporting;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Journal\Contracts\JournalReportingCaptureChangesReader;
use SchoolOrg\Contracts\ReportingCaptureCut;

final readonly class JournalReportingCaptureChangesEloquentReader implements JournalReportingCaptureChangesReader
{
    public function changesBetween(string $epoch, string $afterCursor, string $throughCursor, ?string $schoolId = null): array
    {
        new ReportingCaptureCut($epoch, $afterCursor);
        new ReportingCaptureCut($epoch, $throughCursor);
        if (strlen($afterCursor) > strlen($throughCursor)
            || (strlen($afterCursor) === strlen($throughCursor) && strcmp($afterCursor, $throughCursor) > 0)) {
            throw new InvalidArgumentException('Capture cursor range is reversed.');
        }

        $reportingRows = DB::select(
            'SELECT epoch::text AS epoch, cursor::text AS cursor, ordinal, dataset, operation, before_school_id::text AS before_school_id, after_school_id::text AS after_school_id FROM school.jrn_reporting_capture_changes WHERE epoch = ?::uuid AND cursor > ?::numeric AND cursor <= ?::numeric ORDER BY cursor ASC, ordinal ASC',
            [$epoch, $afterCursor, $throughCursor],
        );
        $giaRows = DB::select(
            'SELECT epoch::text AS epoch, cursor::text AS cursor, ordinal, dataset, operation, before_school_id::text AS before_school_id, after_school_id::text AS after_school_id FROM school.jrn_gia_capture_changes WHERE epoch = ?::uuid AND cursor > ?::numeric AND cursor <= ?::numeric ORDER BY cursor ASC, ordinal ASC',
            [$epoch, $afterCursor, $throughCursor],
        );

        $changes = [];
        foreach ($reportingRows as $row) {
            $entry = $this->formatRow($row->epoch, (string) $row->cursor, (int) $row->ordinal, (string) $row->dataset, (string) $row->operation, $row->before_school_id, $row->after_school_id);
            if ($schoolId === null || in_array($schoolId, $entry['affected_school_ids'], true)) {
                $changes[] = $entry;
            }
        }
        foreach ($giaRows as $row) {
            $dataset = ((string) $row->dataset) === 'admission' ? 'gia_admission' : 'gia_result';
            $entry = $this->formatRow($row->epoch, (string) $row->cursor, (int) $row->ordinal, $dataset, (string) $row->operation, $row->before_school_id, $row->after_school_id);
            if ($schoolId === null || in_array($schoolId, $entry['affected_school_ids'], true)) {
                $changes[] = $entry;
            }
        }

        usort($changes, static fn (array $a, array $b): int => [
            strlen($a['cursor']),
            $a['cursor'],
            $a['ordinal'],
            $a['dataset'],
        ] <=> [
            strlen($b['cursor']),
            $b['cursor'],
            $b['ordinal'],
            $b['dataset'],
        ]);

        return $changes;
    }

    /**
     * @return array{
     *     epoch: string,
     *     cursor: string,
     *     ordinal: int,
     *     owner: string,
     *     dataset: string,
     *     operation: string,
     *     before_school_id: ?string,
     *     after_school_id: ?string,
     *     affected_school_ids: list<string>
     * }
     */
    private function formatRow(
        string $epoch,
        string $cursor,
        int $ordinal,
        string $dataset,
        string $operation,
        ?string $beforeSchoolId,
        ?string $afterSchoolId,
    ): array {
        $affected = array_values(array_unique(array_filter([$beforeSchoolId, $afterSchoolId], static fn (?string $id): bool => is_string($id) && $id !== '')));
        sort($affected, SORT_STRING);

        return [
            'epoch' => $epoch,
            'cursor' => $cursor,
            'ordinal' => $ordinal,
            'owner' => 'Journal',
            'dataset' => $dataset,
            'operation' => $operation,
            'before_school_id' => $beforeSchoolId,
            'after_school_id' => $afterSchoolId,
            'affected_school_ids' => $affected,
        ];
    }
}
