<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\BehaviorNoteFactory;
use Journal\Domain\Enums\BehaviorNoteKind;
use Journal\Domain\Enums\BehaviorSeverity;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string|null $class_session_id
 * @property string $author_id
 * @property BehaviorNoteKind $kind
 * @property BehaviorSeverity|null $severity
 * @property string $text
 * @property bool $is_visible_to_parent
 * @property string|null $ai_task_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_behavior_notes')]
final class BehaviorNote extends Model
{
    /** @use HasFactory<BehaviorNoteFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_visible_to_parent' => 'boolean', 'kind' => BehaviorNoteKind::class, 'severity' => BehaviorSeverity::class];
    }

    protected static function newFactory(): BehaviorNoteFactory
    {
        return BehaviorNoteFactory::new();
    }
}
