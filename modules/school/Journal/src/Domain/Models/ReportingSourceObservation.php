<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** An observation of known rows, never an attestation of closed history. */
#[Table(name: 'jrn_reporting_source_observations')]
final class ReportingSourceObservation extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['row_counts' => 'array', 'gaps' => 'array', 'observed_at' => 'immutable_datetime'];
    }
}
