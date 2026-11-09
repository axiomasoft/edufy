<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Government's accepted daily snapshot head. Its immutable lineage records explicit scope replacement. */
#[Table(name: 'gov_projection_publications')]
final class GovProjectionPublication extends Model
{
    protected $primaryKey = 'kind';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];
}
