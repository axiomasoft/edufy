<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Carbon\CarbonImmutable;
use Government\Database\Factories\GovSchoolContingentSnapshotFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $school_id
 * @property string|null $ministry_id
 * @property string $academic_year_id
 * @property CarbonImmutable $snapshot_date
 * @property string $form_regulation_ref
 * @property string $form_okud
 * @property string $reporting_year_label
 * @property int $students_total
 * @property array<string, mixed> $students_by_grade
 * @property int $admissions_count
 * @property int $withdrawals_count
 * @property int $graduates_count
 * @property string|null $completeness complete|partial|missing; null = unknown (legacy), treated as incomplete
 * @property array<string, mixed>|null $source_provenance
 * @property int|null $gia_participants_count
 * @property int|null $gia_passed_count
 * @property int|null $certificates_issued_count
 * @property int|null $certificates_with_honors_count
 * @property array<string, array<string, int>>|null $staff_by_category
 * @property int|null $staff_total
 * @property array<string, mixed>|null $payload
 * @property string|null $payload_schema_version
 * @property CarbonImmutable|null $submitted_at
 * @property bool $is_backfill
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'gov_school_contingent_snapshots')]
final class GovSchoolContingentSnapshot extends Model
{
    /** @use HasFactory<GovSchoolContingentSnapshotFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'students_by_grade' => 'array',
            'staff_by_category' => 'array',
            'payload' => 'array',
            'source_provenance' => 'array',
            'payload_schema_version' => 'string',
            'is_backfill' => 'boolean',
            'snapshot_date' => 'immutable_date:Y-m-d',
            'submitted_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): GovSchoolContingentSnapshotFactory
    {
        return GovSchoolContingentSnapshotFactory::new();
    }
}
