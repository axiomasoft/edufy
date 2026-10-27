<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Committed retry custody. Credentials are encrypted at rest and excluded from serialization. */
#[Table(name: 'cnt_generation_intents')]
final class CntGenerationIntent extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected $hidden = ['contexts'];

    protected function casts(): array
    {
        return ['contexts' => 'encrypted:array', 'plan' => 'array', 'scope_ids' => 'array', 'jobs' => 'array'];
    }
}
