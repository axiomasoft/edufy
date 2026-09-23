<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Clubs\Database\Factories\ClubAttendanceFactory;
use Clubs\Domain\Enums\ClubAttendanceStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

#[Table(name: 'org_club_attendance')]
final class ClubAttendance extends Model
{
    /** @use HasFactory<ClubAttendanceFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['status' => ClubAttendanceStatus::class];
    }

    protected static function newFactory(): ClubAttendanceFactory
    {
        return ClubAttendanceFactory::new();
    }
}
