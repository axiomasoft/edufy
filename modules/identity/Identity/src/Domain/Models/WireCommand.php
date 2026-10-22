<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Immutable owner-local wire command outcomes (identity.consent.grant|revoke); never contains a credential. */
#[Table(name: 'idt_wire_commands')]
final class WireCommand extends Model
{
    protected $guarded = ['*'];
}
