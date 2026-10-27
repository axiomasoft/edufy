<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/** Authoritative bootstrap facts supply no membership deactivation or restoration provenance. */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'idt_sanction_projection_records')]
final class SanctionProjectionRecord extends Model
{
    use BelongsToTenant;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['sanction_revision' => 'integer', 'deleted' => 'boolean'];
    }
}
