<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'mod_manual_crisis_signals')]
final class ManualCrisisSignal extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = [];
}
