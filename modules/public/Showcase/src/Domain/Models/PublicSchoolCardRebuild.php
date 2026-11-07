<?php

declare(strict_types=1);

namespace Showcase\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'pub_school_card_rebuilds')]
final class PublicSchoolCardRebuild extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['target_generation' => 'integer', 'snapshot_fence_revision' => 'integer', 'changes_cursor_revision' => 'integer', 'entries_processed' => 'integer'];
    }
}
