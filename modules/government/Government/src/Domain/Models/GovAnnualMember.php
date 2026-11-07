<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Illuminate\Database\Eloquent\Model;

/** An official row is visible only through this membership and the complete annual head. */
final class GovAnnualMember extends Model
{
    protected $table = 'gov_annual_members';

    protected $guarded = [];

    public $timestamps = false;

    public $incrementing = false;
}
