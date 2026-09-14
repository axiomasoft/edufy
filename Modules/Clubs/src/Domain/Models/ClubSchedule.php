<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Clubs\Database\Factories\ClubScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'org_club_schedules')]
final class ClubSchedule extends Model
{
    /** @use HasFactory<ClubScheduleFactory> */
    use HasFactory, HasUuids;
    protected $guarded = [];
    protected function casts(): array { return ['valid_from' => 'immutable_date', 'valid_to' => 'immutable_date']; }
    protected static function newFactory(): ClubScheduleFactory { return ClubScheduleFactory::new(); }
}
