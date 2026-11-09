<?php

declare(strict_types=1);

namespace Files\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** SQL-only command outcomes, written by the accepted owner-local wire registry. Never stores an actor credential. */
#[Table(name: 'att_wire_commands')]
final class WireCommand extends Model
{
    protected $guarded = ['*'];
}
