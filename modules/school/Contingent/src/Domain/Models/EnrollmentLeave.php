<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\EnrollmentLeaveFactory;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $enrollment_id
 * @property string $school_id
 * @property Carbon $starts_at
 * @property Carbon|null $planned_until
 * @property Carbon|null $ended_at
 * @property string|null $reason
 * @property string $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'enrollment_id')]
#[Table(name: 'idt_enrollment_leaves')]
final class EnrollmentLeave extends Model
{
    /** @use HasFactory<EnrollmentLeaveFactory> */
    use BelongsToSchool, HasEnrollmentWritePath, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_at' => 'date', 'planned_until' => 'date', 'ended_at' => 'date'];
    }

    protected static function newFactory(): EnrollmentLeaveFactory
    {
        return EnrollmentLeaveFactory::new();
    }
}
