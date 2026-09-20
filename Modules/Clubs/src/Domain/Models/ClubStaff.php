<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Carbon\CarbonImmutable;
use Clubs\Database\Factories\ClubStaffFactory;
use Clubs\Domain\Enums\ClubStaffRole;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $user_id
 * @property string $club_id
 * @property string|null $school_id
 * @property string|null $verification_id
 * @property ClubStaffRole $role
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $ended_at
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'org_club_staff')]
final class ClubStaff extends Model
{
    /** @use HasFactory<ClubStaffFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['role' => ClubStaffRole::class, 'started_at' => 'immutable_date', 'ended_at' => 'immutable_date', 'is_active' => 'boolean'];
    }

    protected static function newFactory(): ClubStaffFactory
    {
        return ClubStaffFactory::new();
    }

    /** @return BelongsTo<ClubStaffVerification, $this> */
    public function verification(): BelongsTo
    {
        return $this->belongsTo(related: ClubStaffVerification::class, foreignKey: 'verification_id');
    }
}
