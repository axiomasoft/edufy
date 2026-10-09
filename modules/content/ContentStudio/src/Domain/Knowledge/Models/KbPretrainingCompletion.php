<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\KbPretrainingCompletionFactory;
use ContentStudio\Domain\Content\Models\VidAsset;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $student_id
 * @property string $topic_id
 * @property ?string $video_ref Optional link to {@see VidAsset} (FK, null on delete).
 * @property CarbonImmutable $completed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'kb_pretraining_completions')]
final class KbPretrainingCompletion extends Model
{
    /** @use HasFactory<KbPretrainingCompletionFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['completed_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): KbPretrainingCompletionFactory
    {
        return KbPretrainingCompletionFactory::new();
    }
}
