<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Owner history is written by the database trigger in the sanction transaction. */
final class SanctionChange extends Model
{
    use BelongsToTenant;

    protected $table = 'mod_sanction_changes';

    protected $primaryKey = 'position';

    protected $guarded = ['*'];

    public $timestamps = false;

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['sanction_revision' => 'integer', 'deleted' => 'boolean'];
    }
}
