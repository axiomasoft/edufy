<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only owner custody; no user authority is conferred. */
#[Table(name: 'cnt_module_publication_preparations')]
final class CntModulePublicationPreparation extends Model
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
        return ['request' => 'array', 'result' => 'array', 'sequence' => 'integer'];
    }

    public function materialBasis(): BelongsTo
    {
        return $this->belongsTo(CntModuleMaterialBasis::class, 'material_basis_id');
    }
}
