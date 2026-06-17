<?php

declare(strict_types=1);

namespace App\Models\Tutoring;

use App\Enums\Tutoring\LearningMode;
use App\Models\Course\Course;
use App\Models\Education\Discipline;
use App\Models\Education\Material;
use App\Models\User\User;
use Database\Factories\Tutoring\TutorStudentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ученик внутри репетиторской регистрации: своя дисциплина, режим обучения, материал/курс и
 * основная цель. primary_goal_id ссылается на tut_goals (FK навешивается отдельной миграцией —
 * цикл students ↔ goals).
 */
#[Table(name: 'tut_students')]
#[Fillable([
    'registration_id', 'student_id', 'discipline_id', 'learning_mode', 'material_id',
    'course_id', 'grade', 'weak_topics', 'primary_goal_id', 'is_active',
])]
final class TutorStudent extends Model
{
    /** @use HasFactory<TutorStudentFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'learning_mode' => LearningMode::class,
            'grade' => 'integer',
            'weak_topics' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<TutoringRegistration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(TutoringRegistration::class, 'registration_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * @return BelongsTo<Discipline, $this>
     */
    public function discipline(): BelongsTo
    {
        return $this->belongsTo(Discipline::class);
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsTo<LearningGoal, $this>
     */
    public function primaryGoal(): BelongsTo
    {
        return $this->belongsTo(LearningGoal::class, 'primary_goal_id');
    }

    /**
     * @return HasMany<LearningGoal, $this>
     */
    public function goals(): HasMany
    {
        return $this->hasMany(LearningGoal::class);
    }
}
