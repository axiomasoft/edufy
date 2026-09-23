<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Carbon\CarbonImmutable;
use Clubs\Database\Factories\ClubMemberFactory;
use Clubs\Domain\Enums\ClubMemberStatus;
use Clubs\Domain\Models\Concerns\HasClubMembershipWritePath;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * @property string $id
 * @property string $club_id
 * @property string|null $school_id
 * @property string $student_id
 * @property ClubMemberStatus $status
 * @property CarbonImmutable|null $joined_at
 * @property CarbonImmutable|null $left_at
 * @property string $created_by
 * @property string|null $parent_approved_by
 * @property CarbonImmutable|null $parent_approved_at
 * @property string|null $reason
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'org_club_members')]
final class ClubMember extends Model
{
    /** @use HasFactory<ClubMemberFactory> */
    use BelongsToSchool, HasClubMembershipWritePath, HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['status' => ClubMemberStatus::class, 'joined_at' => 'immutable_datetime', 'left_at' => 'immutable_datetime', 'parent_approved_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): ClubMemberFactory
    {
        return ClubMemberFactory::new();
    }
}
