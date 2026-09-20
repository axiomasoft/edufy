<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use SchoolOrg\Database\Factories\DisciplineFactory;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property bool $is_active
 */
#[Table(name: 'edu_disciplines')]
final class Discipline extends Model
{
    /** @use HasFactory<DisciplineFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function newFactory(): DisciplineFactory
    {
        return DisciplineFactory::new();
    }
}
