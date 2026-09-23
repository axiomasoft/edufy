<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Clubs\Database\Factories\ClubFactory;
use Clubs\Domain\Enums\ClubKind;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

#[Table(name: 'org_clubs')]
final class Club extends Model
{
    /** @use HasFactory<ClubFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['club_kind' => ClubKind::class, 'is_paid' => 'boolean', 'is_active' => 'boolean'];
    }

    protected static function newFactory(): ClubFactory
    {
        return ClubFactory::new();
    }
}
