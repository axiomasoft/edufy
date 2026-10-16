<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Read-only test view of this AI schema's audit carrier; ordinary tenant scope/SQL guard still apply. */
#[Table(name: 'carrier_audit')]
final class LocalAuditRow extends Model
{
    use BelongsToTenant;

    public $timestamps = false;
}
