<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Content-free exact execution authority; no plaintext token, payload, encrypted handle or key.
 * @property string $id
 * @property string $school_id
 * @property string $token_hash
 * @property string $job_hash
 * @property array<string,mixed> $job
 * @property string $policy
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $revoked_at
 */
#[Table(name: 'transcript_cleanup_grants')]
final class TranscriptCleanupGrant extends Model
{
    use BelongsToTenant;

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['job' => 'array', 'created_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }
}
