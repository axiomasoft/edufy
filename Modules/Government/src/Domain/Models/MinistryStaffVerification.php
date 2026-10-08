<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Carbon\CarbonImmutable;
use Government\Database\Factories\MinistryStaffVerificationFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * @property string $id
 * @property string $user_id
 * @property string $ministry_id
 * @property string $submitted_by
 * @property string $status
 * @property string $basis_kind
 * @property string $basis_reference
 * @property string|null $basis_file_id
 * @property string|null $position
 * @property string|null $request_id
 * @property string|null $case_id
 * @property string|null $review_notes
 * @property string|null $reviewed_by
 * @property bool $prescreen_completed
 * @property bool $basis_verified_offline
 * @property CarbonImmutable $requested_until
 * @property CarbonImmutable $submitted_at
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable|null $basis_verified_at
 */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'idt_ministry_staff_verifications')]
final class MinistryStaffVerification extends Model
{
    /** @use HasFactory<MinistryStaffVerificationFactory> */
    use HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['requested_until' => 'immutable_date:Y-m-d', 'resolved_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime', 'prescreen_started_at' => 'immutable_datetime',
            'prescreen_completed' => 'boolean', 'basis_verified_offline' => 'boolean',
            'basis_verified_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): MinistryStaffVerificationFactory
    {
        return MinistryStaffVerificationFactory::new();
    }
}
