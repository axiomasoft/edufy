<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Immutable owner-local outcomes; never contains a credential. */
#[Table(name: 'org_wire_commands')]
final class WireCommand extends Model
{
    protected $guarded = ['*'];
}
