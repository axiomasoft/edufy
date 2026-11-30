<?php

declare(strict_types=1);

namespace Marketplace\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class SchoolPortal extends Model
{
    use BelongsToTenant;

    protected $table = 'mkt_school_portals';

    protected $primaryKey = 'school_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['school_id', 'store_id', 'channel_id', 'slug', 'status'];
}
