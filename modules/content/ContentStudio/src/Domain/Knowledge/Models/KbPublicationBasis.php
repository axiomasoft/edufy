<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $entry_id
 * @property int $object_revision
 * @property string|null $school_id
 * @property array<string, mixed> $request
 * @property string|null $prescreen_id
 * @property int|null $request_verdict_revision
 * @property string|null $verdict_id
 * @property int|null $policy_version
 * @property int|null $verdict_revision
 */
#[Table(name: 'kb_publication_bases')]
final class KbPublicationBasis extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return ['request' => 'array', 'object_revision' => 'integer', 'policy_version' => 'integer', 'verdict_revision' => 'integer', 'request_verdict_revision' => 'integer'];
    }
}
