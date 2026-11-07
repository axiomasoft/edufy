<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Illuminate\Database\Eloquent\Model;

/** Private per-school generation content; never a public report. SQL retains immutable custody. */
final class GovAnnualStaging extends Model
{
    protected $table = 'gov_annual_staging';

    protected $guarded = [];

    public $timestamps = false;

    public $incrementing = false;
}
