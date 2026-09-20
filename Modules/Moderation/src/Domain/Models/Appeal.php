<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Moderation\Database\Factories\AppealFactory;
use Moderation\Domain\Enums\AppealStatus;
use Platform\Contracts\PersonalData;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * @property string $id
 * @property string $sanction_id
 * @property string $submitted_by
 * @property AppealStatus $status
 * @property string|null $reviewed_by
 * @property string|null $resolution_notes
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'submitted_by')]
#[Table(name: 'mod_appeals')]
final class Appeal extends Model
{
    /** @use HasFactory<AppealFactory> */
    use HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => AppealStatus::class,
            'resolved_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): AppealFactory
    {
        return AppealFactory::new();
    }
}
