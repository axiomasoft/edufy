<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Durable authority, independent of inbox/cache retention and projection rebuilds. */
#[Table(name: 'kb_revision_withdrawals')]
final class KbRevisionWithdrawal extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return false;
    }
}
