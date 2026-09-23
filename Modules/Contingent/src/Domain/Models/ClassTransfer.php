<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\ClassTransferFactory;
use Contingent\Domain\Enums\ClassTransferStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * @property string $id
 * @property string $school_id
 * @property ClassTransferStatus $status
 * @property string $student_id
 * @property string $from_class_id
 * @property string $to_class_id
 * @property string $initiated_by
 * @property string|null $reason
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'org_class_transfers')]
final class ClassTransfer extends Model
{
    /** @use HasFactory<ClassTransferFactory> */
    use BelongsToSchool, HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['status' => ClassTransferStatus::class, 'requested_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): ClassTransferFactory
    {
        return ClassTransferFactory::new();
    }
}
