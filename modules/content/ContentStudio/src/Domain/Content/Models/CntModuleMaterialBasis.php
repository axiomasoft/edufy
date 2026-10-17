<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Immutable owner-local snapshot, not a moderation verdict or publication authorization. */
#[Table(name: 'cnt_module_material_bases')]
final class CntModuleMaterialBasis extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return ['material_revision' => 'integer', 'material' => 'array', 'policy' => 'array'];
    }
}
