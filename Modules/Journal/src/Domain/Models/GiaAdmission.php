<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\GiaAdmissionFactory;
use Journal\Domain\Enums\GiaAdmissionStatus;
use Journal\Domain\Enums\GiaEntranceTestKind;
use Journal\Domain\Enums\GiaEntranceTestResult;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $student_id
 * @property string $level
 * @property GiaAdmissionStatus $status
 * @property \Carbon\CarbonImmutable|null $decided_on
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_gia_admissions')]
final class GiaAdmission extends Model
{
    /** @use HasFactory<GiaAdmissionFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['decided_on' => 'immutable_date', 'no_academic_debt' => 'boolean', 'curriculum_completed' => 'boolean', 'annual_marks_ok' => 'boolean', 'status' => GiaAdmissionStatus::class, 'entrance_test_kind' => GiaEntranceTestKind::class, 'entrance_test_result' => GiaEntranceTestResult::class];
    }

    protected static function newFactory(): GiaAdmissionFactory
    {
        return GiaAdmissionFactory::new();
    }
}
