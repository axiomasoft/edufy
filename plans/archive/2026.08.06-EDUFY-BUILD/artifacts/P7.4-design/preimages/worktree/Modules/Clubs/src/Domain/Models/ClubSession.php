<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Clubs\Database\Factories\ClubSessionFactory;
use Clubs\Domain\Enums\ClubSessionStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

#[Table(name: 'org_club_sessions')]
final class ClubSession extends Model
{
    /** @use HasFactory<ClubSessionFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['date' => 'immutable_date', 'status' => ClubSessionStatus::class];
    }

    protected static function newFactory(): ClubSessionFactory
    {
        return ClubSessionFactory::new();
    }
}
