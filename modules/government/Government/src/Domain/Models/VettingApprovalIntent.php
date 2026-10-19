<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Nonsecret immutable decision binding. Pending custody has no automatic expiry or deletion. */
#[Table(name: 'gov_vetting_approval_intents')]
final class VettingApprovalIntent extends Model
{
    protected $primaryKey = 'operation_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'approval' => 'array', 'file_version_ids' => 'array',
            'basis_revision' => 'integer', 'expires_at' => 'immutable_datetime'];
    }
}
