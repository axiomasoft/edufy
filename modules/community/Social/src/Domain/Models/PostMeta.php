<?php

declare(strict_types=1);

namespace Social\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Social\Database\Factories\PostMetaFactory;
use Social\Domain\Enums\PostMetaKind;

/**
 * @property string $id
 * @property string $sockit_post_ref
 * @property string|null $school_id
 * @property PostMetaKind $kind
 * @property string|null $about_student_id
 * @property array<int, string>|null $depicted_student_ids
 * @property string|null $source_post_ref
 * @property string|null $ai_task_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'about_student_id')]
#[Table(name: 'soc_post_meta')]
final class PostMeta extends Model
{
    /** @use HasFactory<PostMetaFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'kind' => PostMetaKind::class,
            'depicted_student_ids' => 'array',
        ];
    }

    protected static function newFactory(): PostMetaFactory
    {
        return PostMetaFactory::new();
    }
}
