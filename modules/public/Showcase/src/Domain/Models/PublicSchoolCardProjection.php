<?php

declare(strict_types=1);

namespace Showcase\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'pub_school_cards')]
final class PublicSchoolCardProjection extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['generation' => 'integer', 'max_revision' => 'integer', 'tombstone_revision' => 'integer', 'last_expires_at' => 'immutable_datetime', 'conflict_quarantined' => 'boolean', 'active_generation' => 'boolean'];
    }
}
