<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Contracts\AbsenceDocument;
use Journal\Database\Factories\AbsenceEpisodeFactory;
use Journal\Domain\Enums\AbsenceEpisodeStatus;
use Journal\Domain\Enums\AbsenceExcuseKind;
use Journal\Domain\Enums\AbsenceReason;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_absence_episodes')]
final class AbsenceEpisode extends Model
{
    /** @use HasFactory<AbsenceEpisodeFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'confirmed_at' => 'immutable_datetime', 'status' => AbsenceEpisodeStatus::class, 'reason' => AbsenceReason::class, 'excuse_kind' => AbsenceExcuseKind::class];
    }

    public function document(): AbsenceDocument
    {
        $value = json_decode($this->comment ?? '', true);
        if (! is_array($value) || ($value['v'] ?? null) !== 1) {
            return new AbsenceDocument(comment: $this->comment);
        }

        return new AbsenceDocument(number: $value['number'] ?? null, date: $value['date'] ?? null, comment: $value['comment'] ?? null);
    }

    protected static function newFactory(): AbsenceEpisodeFactory
    {
        return AbsenceEpisodeFactory::new();
    }
}
