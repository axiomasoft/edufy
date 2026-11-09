<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'org_public_school_cards')]
final class PublicSchoolCardRecord extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['current_revision' => 'integer', 'human_no_pii_confirmed' => 'boolean', 'approved_at' => 'immutable_datetime', 'withdrawn_at' => 'immutable_datetime'];
    }
}
