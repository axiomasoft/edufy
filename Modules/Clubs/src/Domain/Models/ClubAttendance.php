<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Clubs\Database\Factories\ClubAttendanceFactory;
use Clubs\Domain\Enums\ClubAttendanceStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'org_club_attendance')]
final class ClubAttendance extends Model
{
    /** @use HasFactory<ClubAttendanceFactory> */
    use HasFactory, HasUuids;
    protected $guarded = [];
    protected function casts(): array { return ['status' => ClubAttendanceStatus::class]; }
    protected static function newFactory(): ClubAttendanceFactory { return ClubAttendanceFactory::new(); }
}
