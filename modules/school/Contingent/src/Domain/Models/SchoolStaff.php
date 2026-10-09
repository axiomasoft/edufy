<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\SchoolStaffFactory;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $user_id
 * @property string $school_id
 * @property string|null $position
 * @property Carbon|null $hired_at
 * @property Carbon|null $fired_at
 * @property string|null $education_level
 * @property string|null $qualification_category
 * @property Carbon|null $category_assigned_on
 * @property Carbon|null $teaching_started_on
 * @property string|null $weekly_load_hours
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'idt_school_staff')]
final class SchoolStaff extends Model
{
    /** @use HasFactory<SchoolStaffFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['category_assigned_on' => 'date', 'teaching_started_on' => 'date', 'weekly_load_hours' => 'decimal:2', 'hired_at' => 'date', 'fired_at' => 'date', 'is_active' => 'boolean'];
    }

    protected static function newFactory(): SchoolStaffFactory
    {
        return SchoolStaffFactory::new();
    }
}
