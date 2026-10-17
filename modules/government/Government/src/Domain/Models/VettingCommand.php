<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'gov_vetting_commands')]
final class VettingCommand extends Model
{
    protected $guarded = ['*'];
}
