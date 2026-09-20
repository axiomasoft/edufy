<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\Domain\Models\BelongsToSchool;
use SchoolOrg\Database\Factories\SchoolEventFactory;
use SchoolOrg\Domain\Enums\SchoolEventKind;
use SchoolOrg\Domain\Enums\SchoolEventStatus;

/**
 * @property string $id
 * @property string $school_id
 * @property SchoolEventKind $event_kind
 * @property SchoolEventStatus $status
 * @property Carbon $date
 */
#[Table(name: 'org_school_events')]
final class SchoolEvent extends Model
{
    /** @use HasFactory<SchoolEventFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['event_kind' => SchoolEventKind::class, 'status' => SchoolEventStatus::class, 'date' => 'date'];
    }

    protected static function newFactory(): SchoolEventFactory
    {
        return SchoolEventFactory::new();
    }
}
