<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Первичный сбор голоса или транскрипта ребёнка в базе РФ до внешней передачи.
 *
 * @property string $id
 * @property string $student_id
 * @property string $school_id
 * @property string $kind
 * @property string $body
 * @property string $adapter_name
 * @property CarbonImmutable $stored_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'ai_primary_collections')]
final class AiPrimaryCollection extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'stored_at' => 'immutable_datetime',
        ];
    }
}
