<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $command_id
 * @property string $caller_service
 * @property string $operation
 * @property string $decision_kind
 * @property string $actor_id
 * @property string|null $school_id
 * @property string $owner
 * @property string $object_type
 * @property string $object_id
 * @property int $object_revision
 * @property string $content_hash
 * @property string $prescreen_id
 * @property string $held_id
 * @property string|null $case_id
 * @property int $policy_version
 * @property int $before_verdict_revision
 * @property int $after_verdict_revision
 * @property string $disposition
 * @property string|null $reason_code
 * @property string|null $reason_note
 * @property string|null $predecessor_decision_id
 * @property string|null $superseded_by_decision_id
 * @property string $authority_issuer
 * @property string $authority_policy_version
 * @property string $authority_grant_version
 * @property string|null $authority_assignment_ref
 * @property string $authority_receipt_ref
 * @property string $input_hash
 * @property array<string, mixed> $receipt
 * @property CarbonImmutable $committed_at
 */
#[Table(name: 'mod_held_review_decisions')]
final class HeldReviewDecision extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'object_revision' => 'integer',
            'policy_version' => 'integer',
            'before_verdict_revision' => 'integer',
            'after_verdict_revision' => 'integer',
            'receipt' => 'array',
            'committed_at' => 'immutable_datetime',
        ];
    }

    public function allowsPlatformSchoolRows(): bool
    {
        return false;
    }
}
