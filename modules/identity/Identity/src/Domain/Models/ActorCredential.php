<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Opaque actor credential. Only the sha256 hash is stored.
 *
 * @property string $id
 * @property string $credential_hash
 * @property string $audience
 * @property string $account_id
 * @property string $session_id
 * @property int $session_revision
 * @property int $principal_revision
 * @property array|null $authorization
 * @property string|null $source_credential_id
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable $created_at
 */
#[PersonalData(subject: 'account_id')]
#[Table(name: 'idt_actor_credentials', timestamps: false)]
final class ActorCredential extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'authorization' => 'array',
            'session_revision' => 'integer',
            'principal_revision' => 'integer',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
