<?php

declare(strict_types=1);

namespace Messenger\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Messenger\Database\Factories\ModerationRecordFactory;
use Messenger\Domain\Enums\ModerationRecordStatus;
use Messenger\Domain\Enums\ModerationVerdict;

/**
 * @property string $id
 * @property string $chatom_message_ref
 * @property string|null $school_id
 * @property ModerationRecordStatus $status
 * @property ModerationVerdict|null $verdict
 * @property string|null $ai_task_id
 * @property string|null $report_id
 * @property string|null $hidden_by
 * @property CarbonImmutable|null $hidden_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'hidden_by')]
#[Table(name: 'msg_moderation_records')]
final class ModerationRecord extends Model
{
    /** @use HasFactory<ModerationRecordFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'status' => ModerationRecordStatus::class,
            'verdict' => ModerationVerdict::class,
            'hidden_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): ModerationRecordFactory
    {
        return ModerationRecordFactory::new();
    }
}
