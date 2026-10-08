<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Carbon\CarbonImmutable;
use Government\Database\Factories\MinistryStaffFactory;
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
 * @property string|null $verification_id
 * @property CarbonImmutable|null $expires_at
 * @property string|null $position
 * @property CarbonImmutable|null $appointed_at
 * @property CarbonImmutable|null $revoked_at
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'idt_ministry_staff')]
final class MinistryStaff extends Model
{
    /** @use HasFactory<MinistryStaffFactory> */
    use HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_date:Y-m-d',
            'appointed_at' => 'immutable_date:Y-m-d',
            'revoked_at' => 'immutable_date:Y-m-d',
            'is_active' => 'boolean',
        ];
    }

    protected static function newFactory(): MinistryStaffFactory
    {
        return MinistryStaffFactory::new();
    }
}
