<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Clubs\Database\Factories\ClubStaffFactory;
use Clubs\Domain\Enums\ClubStaffRole;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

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
}
