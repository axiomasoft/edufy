<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Consumer facts, not a complete directory of active Moderation grounds.
 * Incomplete projection aborts terminal delivery; explicit redelivery also retries legacy acknowledged pending facts.
 * Reactivation also requires event-owned membership provenance.
 *
 * @property string $id
 * @property string $user_id
 * @property string $kind
 * @property string $sanction_status
 * @property int $sanction_revision
 * @property bool $restoration_pending
 * @property bool $deleted
 */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'idt_staff_sanctions')]
final class StaffSanction extends Model
{
    use BelongsToTenant;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** School restoration must also see platform blockers, never another school's rows. */
    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['sanction_revision' => 'integer', 'restoration_pending' => 'boolean', 'deleted' => 'boolean'];
    }
}
