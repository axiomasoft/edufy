<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Carbon\CarbonImmutable;
use Clubs\Database\Factories\ClubSessionFactory;
use Clubs\Domain\Enums\ClubSessionStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $club_id
 * @property ?string $school_id
 * @property string|null $schedule_id
 * @property CarbonImmutable $date
 * @property string $starts_at
 * @property string $ends_at
 * @property string|null $room_id
 * @property string|null $topic
 * @property string|null $conducted_by
 * @property ClubSessionStatus $status
 * @property string|null $notes
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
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
