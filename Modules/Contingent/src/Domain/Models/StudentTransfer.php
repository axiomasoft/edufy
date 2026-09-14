<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Contingent\Database\Factories\StudentTransferFactory;
use Contingent\Domain\Enums\StudentTransferStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToRelatedSchool;

#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_student_transfers')]
final class StudentTransfer extends Model
{
    /** @use HasFactory<StudentTransferFactory> */
    use BelongsToRelatedSchool, HasFactory, HasUuids;

    protected static function schoolRelation(): array
    {
        return ['from_school_id', null];
    }

    protected $guarded = [];

    protected function casts(): array
    {
        return ['status' => StudentTransferStatus::class, 'requested_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): StudentTransferFactory
    {
        return StudentTransferFactory::new();
    }
}
