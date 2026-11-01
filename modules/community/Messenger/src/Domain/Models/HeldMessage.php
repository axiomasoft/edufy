<?php

declare(strict_types=1);

namespace Messenger\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Messenger\Database\Factories\HeldMessageFactory;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;

/**
 * @property string $id
 * @property string $chatom_channel_ref
 * @property string $sender_id
 * @property string|null $body
 * @property array<string, mixed>|null $attachments
 * @property string|null $client_message_id
 * @property HeldMessageStatus $status
 * @property HeldMessageVerdict $verdict
 * @property string|null $ai_task_id
 * @property string|null $school_id
 * @property string|null $source_key
 * @property string|null $source_hash
 * @property string|null $prescreen_request_id
 * @property string|null $prescreen_id
 * @property string|null $released_by
 * @property string $report_id
 * @property string|null $released_message_ref
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'sender_id')]
#[Table(name: 'msg_held_messages')]
final class HeldMessage extends Model
{
    /** @use HasFactory<HeldMessageFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'attachments' => 'array',
            'status' => HeldMessageStatus::class,
            'verdict' => HeldMessageVerdict::class,
        ];
    }

    protected static function newFactory(): HeldMessageFactory
    {
        return HeldMessageFactory::new();
    }
}
