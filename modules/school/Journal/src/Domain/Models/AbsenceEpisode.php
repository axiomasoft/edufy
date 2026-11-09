<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Contracts\AbsenceDocument;
use Journal\Database\Factories\AbsenceEpisodeFactory;
use Journal\Domain\Enums\AbsenceEpisodeStatus;
use Journal\Domain\Enums\AbsenceExcuseKind;
use Journal\Domain\Enums\AbsenceReason;

/**
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property AbsenceReason $reason
 * @property AbsenceExcuseKind|null $excuse_kind
 * @property string|null $document_file_id
 * @property AbsenceEpisodeStatus $status
 * @property string $declared_by
 * @property string|null $confirmed_by
 * @property CarbonImmutable|null $confirmed_at
 * @property string|null $comment
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_absence_episodes')]
final class AbsenceEpisode extends Model
{
    /** @use HasFactory<AbsenceEpisodeFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'confirmed_at' => 'immutable_datetime', 'status' => AbsenceEpisodeStatus::class, 'reason' => AbsenceReason::class, 'excuse_kind' => AbsenceExcuseKind::class];
    }

    public function document(): AbsenceDocument
    {
        $comment = $this->comment;
        if (! is_string($comment) || $comment === '') {
            return new AbsenceDocument(comment: is_string($comment) ? $comment : null);
        }

        $value = json_decode($comment, true);
        if (! is_array($value) || ($value['v'] ?? null) !== 1) {
            return new AbsenceDocument(comment: $comment);
        }

        $number = $value['number'] ?? null;
        $date = $value['date'] ?? null;
        $documentComment = $value['comment'] ?? null;

        return new AbsenceDocument(
            number: is_string($number) ? $number : null,
            date: is_string($date) ? $date : null,
            comment: is_string($documentComment) ? $documentComment : null,
        );
    }

    protected static function newFactory(): AbsenceEpisodeFactory
    {
        return AbsenceEpisodeFactory::new();
    }
}
