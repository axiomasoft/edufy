<?php

declare(strict_types=1);

namespace App\Models\Lesson;

use App\Enums\Lesson\AssignmentSource;
use App\Models\Course\CourseStep;
use App\Models\Education\Discipline;
use App\Models\Education\Material;
use App\Models\Library\TextbookPage;
use App\Models\Organization\SchoolClass;
use App\Models\User\User;
use Database\Factories\Lesson\AssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Задание — источник условия задачи (учитель, родитель, фото учебника, ИИ, шаг курса).
 * Может быть на класс или индивидуально. topics привязывают к карте знаний.
 */
#[Table(name: 'lsn_assignments')]
#[Fillable([
    'source', 'created_by', 'class_id', 'student_id', 'discipline_id', 'material_id',
    'textbook_page_id', 'course_step_id', 'title', 'description', 'topics', 'due_at',
])]
final class Assignment extends Model
{
    /** @use HasFactory<AssignmentFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => AssignmentSource::class,
            'topics' => 'array',
            'due_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /** @return BelongsTo<User, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /** @return BelongsTo<Discipline, $this> */
    public function discipline(): BelongsTo
    {
        return $this->belongsTo(Discipline::class);
    }

    /** @return BelongsTo<Material, $this> */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /** @return BelongsTo<TextbookPage, $this> */
    public function textbookPage(): BelongsTo
    {
        return $this->belongsTo(TextbookPage::class);
    }

    /** @return BelongsTo<CourseStep, $this> */
    public function courseStep(): BelongsTo
    {
        return $this->belongsTo(CourseStep::class, 'course_step_id');
    }
}
