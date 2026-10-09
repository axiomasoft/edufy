<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\GiaAdmissionFactory;
use Journal\Domain\Enums\GiaAdmissionStatus;
use Journal\Domain\Enums\GiaEntranceTestKind;
use Journal\Domain\Enums\GiaEntranceTestResult;

/**
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $academic_year_id
 * @property string $level
 * @property GiaAdmissionStatus $status
 * @property bool $no_academic_debt
 * @property bool $curriculum_completed
 * @property bool $annual_marks_ok
 * @property GiaEntranceTestKind|null $entrance_test_kind
 * @property GiaEntranceTestResult|null $entrance_test_result
 * @property CarbonImmutable|null $decided_on
 * @property string|null $order_id
 * @property string|null $comment
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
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
