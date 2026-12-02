<?php

declare(strict_types=1);

namespace Files\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $operation_id
 * @property string $caller_service
 * @property string $object_type
 * @property string $object_id
 * @property string $actor_account_id
 * @property string $purpose
 * @property int|null $expected_object_revision
 * @property string|null $status_input_hash
 * @property string $scope_type
 * @property string|null $scope_id
 * @property CarbonImmutable $expires_at
 */
#[Table(name: 'att_prepared_attachments')]
final class PreparedAttachment extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'expected_object_revision' => 'integer',
        ];
    }

    /** @return HasMany<PreparedAttachmentFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(PreparedAttachmentFile::class, 'prepared_id');
    }
}
