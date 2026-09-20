<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\StaffVerificationFactory;
use Contingent\Domain\Enums\StaffVerificationStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * @property string $id
 * @property string $school_id
 * @property StaffVerificationStatus $status
 * @property string $school_staff_id
 * @property string|null $request_id
 * @property string|null $case_id
 * @property string|null $reviewed_by
 * @property string|null $review_notes
 * @property CarbonImmutable|null $resolved_at
 * @property string|null $reused_from_verification_id
 * @property array<string, mixed>|null $documents
 * @property string|null $prescreen_content
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'school_staff_id')]
#[Table(name: 'idt_staff_verifications')]
final class StaffVerification extends Model
{
    /** @use HasFactory<StaffVerificationFactory> */
    use BelongsToSchool, HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['status' => StaffVerificationStatus::class, 'resolved_at' => 'immutable_datetime', 'documents' => 'array'];
    }

    protected static function newFactory(): StaffVerificationFactory
    {
        return StaffVerificationFactory::new();
    }

    /** @return BelongsTo<SchoolStaff, $this> */
    public function schoolStaff(): BelongsTo
    {
        return $this->belongsTo(related: SchoolStaff::class, foreignKey: 'school_staff_id');
    }
}
