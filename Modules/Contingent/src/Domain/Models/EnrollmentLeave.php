<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Contingent\Database\Factories\EnrollmentLeaveFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToRelatedSchool;

#[PersonalData(subject: 'enrollment_id')]
#[Table(name: 'idt_enrollment_leaves')]
final class EnrollmentLeave extends Model
{
    /** @use HasFactory<EnrollmentLeaveFactory> */
    use BelongsToRelatedSchool, HasFactory, HasUuids;

    protected static function schoolRelation(): array
    {
        return ['enrollment_id', SchoolEnrollment::class];
    }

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
