<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string $period_id
 * @property string $kind
 * @property string $composition_version
 * @property string $request_hash
 * @property string $idempotency_key
 * @property int $entry_count
 * @property string $finalized_by
 * @property CarbonImmutable $finalized_at
 * @property string|null $signature_ref
 * @property string|null $revises_statement_id
 * @property string $archive_kind
 * @property CarbonImmutable|null $retention_anchor
 * @property CarbonImmutable|null $retain_until
 */
#[PersonalData(subject: 'finalized_by')]
#[Table(name: 'jrn_finalized_statements')]
final class FinalizedStatement extends Model
{
    use BelongsToSchool, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['finalized_at' => 'immutable_datetime', 'retention_anchor' => 'immutable_date', 'retain_until' => 'immutable_datetime', 'entry_count' => 'integer'];
    }
}
