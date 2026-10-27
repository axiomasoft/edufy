<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'ai_wire_commands')]
final class WireCommand extends Model {}
