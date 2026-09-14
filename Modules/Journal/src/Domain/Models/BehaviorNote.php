<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\BehaviorNoteFactory;
use Journal\Domain\Enums\BehaviorNoteKind;
use Journal\Domain\Enums\BehaviorSeverity;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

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
