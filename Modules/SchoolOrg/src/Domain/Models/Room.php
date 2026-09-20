<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;
use SchoolOrg\Database\Factories\RoomFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string|null $building_id
 * @property array<string, mixed>|null $equipment
 * @property bool $is_active
 */
#[Table(name: 'org_rooms')]
final class Room extends Model
{
    /** @use HasFactory<RoomFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['equipment' => 'array', 'is_active' => 'boolean'];
    }

    protected static function newFactory(): RoomFactory
    {
        return RoomFactory::new();
    }
}
