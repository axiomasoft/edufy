<?php

declare(strict_types=1);

namespace Analytics\Domain\Models;

use Analytics\Database\Factories\ParentDigestFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string $id
 * @property string $parent_id
 * @property string $student_id
 * @property string|null $school_id
 * @property CarbonImmutable|null $last_mark_at
 * @property int $unread_summaries_count
 * @property int $open_disputes_count
 * @property int $pending_homework_count
 * @property string|null $latest_summary_id
 * @property string|null $latest_recommendation_id
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'parent_id')]
#[Table(name: 'jrn_parent_digest')]
final class ParentDigest extends Model
{
    /** @use HasFactory<ParentDigestFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    public const CREATED_AT = null;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'last_mark_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): ParentDigestFactory
    {
        return ParentDigestFactory::new();
    }
}
