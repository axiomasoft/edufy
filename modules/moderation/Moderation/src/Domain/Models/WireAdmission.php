<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Exact wire operation custody before external preparation, including unresolved attempts. */
#[Table(name: 'mod_wire_admissions')]
final class WireAdmission extends Model
{
    protected $guarded = ['*'];
}
