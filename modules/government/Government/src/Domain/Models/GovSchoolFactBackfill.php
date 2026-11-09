<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Durable request custody, addressed by school and canonical request hash. */
#[Table(name: 'gov_school_fact_backfills')]
final class GovSchoolFactBackfill extends Model
{
    use BelongsToTenant;

    protected $guarded = [];
}
