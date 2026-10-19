<?php

declare(strict_types=1);

namespace Identity\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/** Test read of the owner-local audit carrier. Not a domain model. */
final class CarrierAuditProbe extends Model
{
    protected $table = 'carrier_audit';

    public $timestamps = false;
}
