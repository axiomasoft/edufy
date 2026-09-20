<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Carbon\CarbonImmutable;
use Government\Database\Factories\SchoolMinistryHistoryFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string $ministry_id
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_to
 * @property string|null $reason
 * @property string $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'org_school_ministry_history')]
final class SchoolMinistryHistory extends Model
{
    /** @use HasFactory<SchoolMinistryHistoryFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_date:Y-m-d',
            'valid_to' => 'immutable_date:Y-m-d',
        ];
    }

    protected static function newFactory(): SchoolMinistryHistoryFactory
    {
        return SchoolMinistryHistoryFactory::new();
    }
}
