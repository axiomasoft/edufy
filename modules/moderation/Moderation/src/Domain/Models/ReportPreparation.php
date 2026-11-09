<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Optional danger-report handoff custody; a started unknown handoff is never redispatched. */
#[Table(name: 'mod_report_preparations')]
final class ReportPreparation extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $primaryKey = 'source_key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['ai_failed' => 'boolean'];
    }
}
