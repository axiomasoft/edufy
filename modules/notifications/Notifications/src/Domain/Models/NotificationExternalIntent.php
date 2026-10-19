<?php

declare(strict_types=1);

namespace Notifications\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $caller_service
 * @property string $operation_id
 * @property string $input_hash
 * @property string $delivery_key
 * @property string $category
 * @property string $authorization_ref
 * @property int $visibility_revision
 * @property string $purpose
 * @property int $purpose_version
 * @property list<string> $recipient_ids
 * @property bool $sensitive
 * @property string $state
 * @property string|null $provider_key
 * @property string|null $reason
 * @property string|null $successor_of
 */
#[Table(name: 'notification_external_intents')]
final class NotificationExternalIntent extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'visibility_revision' => 'integer',
            'purpose_version' => 'integer',
            'recipient_ids' => 'array',
            'recipient_results' => 'array',
            'sensitive' => 'boolean',
        ];
    }
}
