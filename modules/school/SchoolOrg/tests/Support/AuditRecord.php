<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * C1.1: read model of the school's own audit carrier (carrier_audit, AuditPort B4.1) for assertions. The school no
 * longer writes Platform's audit_log.
 *
 * @property string $action
 * @property array<string, mixed>|null $payload
 */
final class AuditRecord extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'carrier_audit';

    protected $guarded = [];

    protected $casts = ['payload' => 'array', 'created_at' => 'immutable_datetime'];
}
