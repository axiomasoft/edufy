<?php

declare(strict_types=1);

namespace Files\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $caller_service
 * @property string|null $operation_id
 * @property string $purpose
 * @property string $content_type
 * @property int $size_bytes
 * @property string $sha256
 * @property string $scope_type
 * @property string|null $scope_id
 * @property CarbonImmutable $expires_at
 */
#[Table(name: 'att_uploads')]
final class UploadIntent extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'size_bytes' => 'integer',
        ];
    }
}
