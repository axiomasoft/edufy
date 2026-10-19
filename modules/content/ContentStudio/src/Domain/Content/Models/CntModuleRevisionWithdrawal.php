<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'cnt_module_revision_withdrawals')]
final class CntModuleRevisionWithdrawal extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return false;
    }
}
