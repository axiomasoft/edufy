<?php

declare(strict_types=1);

namespace Notifications\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $caller_service
 * @property string $authorization_ref
 * @property int $revision
 * @property bool $allowed
 */
#[Table(name: 'notification_external_authorizations')]
final class NotificationExternalAuthorization extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'allowed' => 'boolean',
        ];
    }
}
