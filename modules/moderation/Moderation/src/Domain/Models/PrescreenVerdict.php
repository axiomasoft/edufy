<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * C5.1 verdict of one product object revision (owner, object, revision, content hash, policy version).
 *
 * @property string $id
 * @property string|null $school_id
 * @property string $owner
 * @property string $object_type
 * @property string $object_id
 * @property int $object_revision
 * @property string $content_hash
 * @property int $policy_version
 * @property string $source
 * @property string $verdict
 * @property string $status
 * @property string|null $held_id
 * @property string|null $case_id
 * @property list<string>|null $reasons
 * @property int $revision
 * @property string|null $revoke_reason
 * @property string $preparation
 * @property string|null $request_binding
 * @property array<string, mixed>|null $prepared_outcome
 */
#[Table(name: 'mod_prescreen_verdicts')]
final class PrescreenVerdict extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return [
            'object_revision' => 'integer',
            'policy_version' => 'integer',
            'revision' => 'integer',
            'reasons' => 'array',
            'prepared_outcome' => 'array',
            'revoked_at' => 'immutable_datetime',
        ];
    }
}
