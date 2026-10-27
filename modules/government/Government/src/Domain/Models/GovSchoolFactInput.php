<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Access uses the full school/form/period key; model-instance writes are not used. */
#[Table(name: 'gov_school_fact_inputs')]
final class GovSchoolFactInput extends Model
{
    use BelongsToTenant;

    protected $guarded = [];
}
