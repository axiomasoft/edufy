<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Services;

use Government\Domain\Models\GovSchoolContingentSnapshot;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;

final readonly class ContingentSnapshotExporter
{
    public function __construct(
        private SettingsPort $settings,
        private TenantContext $tenant,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function exportRows(string $schoolId): array
    {
        $rolloutDate = $this->platformString(key: 'gov.contingent_wave_rollout_date');

        return $this->tenant->runForSchool(
            schoolId: $schoolId,
            operation: function () use ($schoolId, $rolloutDate): array {
                $snapshotModel = new GovSchoolContingentSnapshot;

                return array_values(GovSchoolContingentSnapshot::query()
                    ->where(column: $snapshotModel->qualifyColumn('school_id'), operator: '=', value: $schoolId)
                    ->orderBy($snapshotModel->qualifyColumn('snapshot_date'))
                    ->get()
                    ->filter(fn (GovSchoolContingentSnapshot $row): bool => $this->isExportable(row: $row, rolloutDate: $rolloutDate))
                    ->map(fn (GovSchoolContingentSnapshot $row): array => $this->serializeRow(row: $row))
                    ->all());
            },
        );
    }

    public function exportDocument(string $schoolId): string
    {
        $rows = $this->exportRows(schoolId: $schoolId);
        $format = $this->platformString(key: 'gov.contingent_export_format');

        return match ($format) {
            'csv' => $this->toCsv(rows: $rows),
            default => json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        };
    }

    private function isExportable(GovSchoolContingentSnapshot $row, string $rolloutDate): bool
    {
        if ($row->is_backfill) {
            return false;
        }

        return $row->snapshot_date->toDateString() >= $rolloutDate;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRow(GovSchoolContingentSnapshot $row): array
    {
        return [
            'school_id' => $row->school_id,
            'ministry_id' => $row->ministry_id,
            'academic_year_id' => $row->academic_year_id,
            'form_regulation_ref' => $row->form_regulation_ref,
            'form_okud' => $row->form_okud,
            'reporting_year_label' => $row->reporting_year_label,
            'snapshot_date' => $row->snapshot_date->toDateString(),
            'submitted_at' => $row->submitted_at?->toIso8601String(),
            'students_total' => $row->students_total,
            'students_by_grade' => $row->students_by_grade,
            'admissions_count' => $row->admissions_count,
            'withdrawals_count' => $row->withdrawals_count,
            'graduates_count' => $row->graduates_count,
            'staff_total' => $row->staff_total,
            'payload' => $row->payload,
            'payload_schema_version' => $row->payload_schema_version,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function toCsv(array $rows): string
    {
        if ($rows === []) {
            return '';
        }

        $headers = array_keys($rows[0]);
        $lines = [implode(',', $headers)];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(
                static fn (mixed $value): string => str_replace('"', '""', is_scalar($value) || $value === null ? (string) json_encode($value, JSON_THROW_ON_ERROR) : json_encode($value, JSON_THROW_ON_ERROR)),
                array_values($row),
            ));
        }

        return implode("\n", $lines);
    }

    private function platformString(string $key): string
    {
        $value = $this->tenant->runPlatform(
            fn (): mixed => $this->settings->resolve(key: $key),
        );
        if (! is_string($value) || $value === '') {
            throw new \LogicException("Setting {$key} must be a non-empty string.");
        }

        return $value;
    }
}
