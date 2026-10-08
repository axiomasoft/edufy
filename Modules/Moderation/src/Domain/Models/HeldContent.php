<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Moderation\Domain\Enums\HeldContentStatus;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string|null $school_id
 * @property string $surface
 * @property string $content_ref
 * @property string $body
 * @property string $original_body
 * @property string $request_id
 * @property string|null $case_id
 * @property HeldContentStatus $status
 * @property bool $minor_surface
 * @property string|null $resolved_by
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'mod_held_content')]
final class HeldContent extends Model
{
    use BelongsToSchool, HasUuids;

    protected $guarded = [];

    protected $hidden = ['original_body', 'body'];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'status' => HeldContentStatus::class,
            'minor_surface' => 'boolean',
            'resolved_at' => 'immutable_datetime',
        ];
    }
}
