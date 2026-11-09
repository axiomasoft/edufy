<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $source_id
 * @property int $source_revision
 * @property string $original_id
 * @property int $rights_revision
 * @property string|null $predecessor_id
 * @property string|null $superseded_by_id
 * @property string $operation_id
 * @property string $input_hash
 * @property string $reviewer_id
 * @property string $authority_receipt_ref
 * @property string $evidence_ref
 * @property string $rights_basis
 * @property string $basis_reference
 * @property string $processing_policy_ref
 * @property string $processing_policy_revision
 * @property list<string> $allowed_actions
 * @property list<string> $denied_actions
 * @property list<string> $allowed_purposes
 * @property list<string> $allowed_audiences
 * @property int|null $age_min
 * @property int|null $age_max
 * @property bool $unbounded_age_adjudicated
 * @property list<string> $allowed_regions
 * @property list<string> $provider_residency_constraints
 * @property bool $cross_border_allowed
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $expires_at
 * @property bool $indefinite_term_adjudicated
 * @property string $status
 * @property string|null $revoked_by
 * @property CarbonImmutable|null $revoked_at
 * @property string|null $revoke_reason
 * @property string|null $revoke_operation_id
 * @property CarbonImmutable $created_at
 */
#[Table(name: 'kb_material_rights_revisions')]
final class KbMaterialRightsRevision extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    public function getDateFormat(): string
    {
        return static::$resolver !== null ? parent::getDateFormat() : 'Y-m-d H:i:s';
    }

    protected function casts(): array
    {
        return [
            'source_revision' => 'integer',
            'rights_revision' => 'integer',
            'allowed_actions' => 'array',
            'denied_actions' => 'array',
            'allowed_purposes' => 'array',
            'allowed_audiences' => 'array',
            'age_min' => 'integer',
            'age_max' => 'integer',
            'unbounded_age_adjudicated' => 'bool',
            'allowed_regions' => 'array',
            'provider_residency_constraints' => 'array',
            'cross_border_allowed' => 'bool',
            'effective_from' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'indefinite_term_adjudicated' => 'bool',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<KbSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(KbSource::class, 'source_id');
    }

    /** @return BelongsTo<KbMaterialOriginal, $this> */
    public function original(): BelongsTo
    {
        return $this->belongsTo(KbMaterialOriginal::class, 'original_id');
    }

    public function isCurrentAt(CarbonImmutable $at, int $currentSourceRevision, ?string $activeOriginalId): bool
    {
        if ($this->status !== 'active' || $this->revoked_at !== null) {
            return false;
        }
        if ($this->source_revision !== $currentSourceRevision) {
            return false;
        }
        if ($activeOriginalId === null || $this->original_id !== $activeOriginalId) {
            return false;
        }
        if ($at->lt($this->effective_from)) {
            return false;
        }
        if ($this->expires_at !== null) {
            return $at->lt($this->expires_at);
        }

        return $this->indefinite_term_adjudicated;
    }
}
