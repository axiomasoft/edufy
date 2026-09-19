<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use ContentStudio\Database\Factories\KbPretrainingCompletionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;

/**
 * @property string $id
 * @property string $student_id
 * @property string $topic_id
 * @property ?string $video_ref Deferred FK to vid_* — obligation P12 (D25).
 * @property \DateTimeInterface $completed_at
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
