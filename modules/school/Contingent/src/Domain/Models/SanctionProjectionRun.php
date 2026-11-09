<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'idt_sanction_projection_runs')]
final class SanctionProjectionRun extends Model
{
    use BelongsToTenant;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'pages' => 'integer', 'reconciliation_complete' => 'boolean'];
    }
}
