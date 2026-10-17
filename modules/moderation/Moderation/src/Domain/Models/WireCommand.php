<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Immutable outcomes of the six bound commands; never contains an actor credential. */
#[Table(name: 'mod_wire_commands')]
final class WireCommand extends Model
{
    protected $guarded = ['*'];
}
