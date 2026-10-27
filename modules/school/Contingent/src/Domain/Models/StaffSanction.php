<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Consumer facts, not a complete directory of active Moderation grounds.
 * restoration_pending requests reconciliation, never authorizes reactivation:
 * a terminal event can arrive without this consumer having deactivated any membership.
 *
 * @property string $id
 * @property string $user_id
 * @property string $kind
 * @property string $sanction_status
 * @property int $sanction_revision
 * @property bool $restoration_pending
 */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'idt_staff_sanctions')]
final class StaffSanction extends Model
{
    use BelongsToTenant;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['sanction_revision' => 'integer', 'restoration_pending' => 'boolean'];
    }
}
