<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Contracts\JournalException;
use Journal\Database\Factories\AssignmentFactory;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string $source
 * @property string|null $created_by
 * @property string|null $class_id
 * @property string|null $study_group_id
 * @property string|null $student_id
 * @property string|null $class_subject_id
 * @property string $discipline_id
 * @property string|null $class_session_id
 * @property string|null $term_id
 * @property string|null $title
 * @property string $description
 * @property array<string, mixed>|null $topics
 * @property CarbonImmutable|null $due_at
 * @property bool $due_visible_to_parent
 * @property CarbonImmutable|null $created_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'lsn_assignments')]
final class Assignment extends Model
{
    /** @use HasFactory<AssignmentFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['topics' => 'array', 'due_at' => 'immutable_datetime', 'due_visible_to_parent' => 'boolean', 'created_at' => 'immutable_datetime'];
    }

    public function classSubjectId(): string
    {
        $id = $this->getAttribute('class_subject_id');
        if (! is_string($id) || $id === '') {
            throw new JournalException('Заданию не назначено преподавание журнала.');
        }

        return $id;
    }

    protected static function newFactory(): AssignmentFactory
    {
        return AssignmentFactory::new();
    }
}
