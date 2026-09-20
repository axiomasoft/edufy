<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\SchoolStaffFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $user_id
 * @property string $school_id
 * @property string|null $position
 * @property Carbon|null $hired_at
 * @property Carbon|null $fired_at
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
        return ['hired_at' => 'date', 'fired_at' => 'date', 'is_active' => 'boolean'];
    }

    protected static function newFactory(): SchoolStaffFactory
    {
        return SchoolStaffFactory::new();
    }
}
