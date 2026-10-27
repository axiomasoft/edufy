<?php

declare(strict_types=1);

namespace Analytics\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'jrn_school_fact_publications')]
final class SchoolFactPublication extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['request' => 'array', 'result_meta' => 'array', 'published_at' => 'immutable_datetime'];
    }
}
