<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Clubs\Database\Factories\ClubMemberFactory;
use Clubs\Domain\Enums\ClubMemberStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

#[Table(name: 'org_club_members')]
final class ClubMember extends Model
{
    /** @use HasFactory<ClubMemberFactory> */
    use BelongsToSchool, HasFactory, HasUuids;
    protected $guarded = [];
    protected function casts(): array { return ['status' => ClubMemberStatus::class, 'joined_at' => 'immutable_datetime', 'left_at' => 'immutable_datetime', 'parent_approved_at' => 'immutable_datetime']; }
    protected static function newFactory(): ClubMemberFactory { return ClubMemberFactory::new(); }
}
