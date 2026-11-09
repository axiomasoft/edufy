<?php

declare(strict_types=1);

namespace Files\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $file_version_id
 * @property string $caller_service
 * @property string $owner_service
 * @property string $actor_account_id
 * @property int $version_number
 * @property string $sha256
 * @property string $object_type
 * @property string $object_id
 * @property int|null $expected_object_revision
 * @property string $scope_type
 * @property string|null $scope_id
 * @property string $purpose
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $revoked_at
 */
#[Table(name: 'att_download_receipts')]
final class DownloadReceipt extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'expected_object_revision' => 'integer',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
