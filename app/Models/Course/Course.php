<?php

declare(strict_types=1);

namespace App\Models\Course;

use App\Enums\Course\CourseScope;
use App\Models\Education\Discipline;
use App\Models\Education\Methodology;
use App\Models\User\User;
use Database\Factories\Course\CourseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Платформенный курс Edufy: нацелен на конкретные слабые темы / экзамен. Доступен в школьном
 * и/или репетиторском режиме (scope). target_weak_topics питает подбор курса под проблему ученика.
 */
#[Table(name: 'crs_courses')]
#[Fillable([
    'discipline_id', 'title', 'description', 'target_weak_topics', 'grade_from', 'grade_to',
    'estimated_lessons', 'methodology_id', 'scope', 'is_published', 'created_by',
])]
final class Course extends Model
{
    /** @use HasFactory<CourseFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target_weak_topics' => 'array',
            'grade_from' => 'integer',
            'grade_to' => 'integer',
            'estimated_lessons' => 'integer',
            'scope' => CourseScope::class,
            'is_published' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Discipline, $this>
     */
    public function discipline(): BelongsTo
    {
        return $this->belongsTo(Discipline::class);
    }

    /**
     * @return BelongsTo<Methodology, $this>
     */
    public function methodology(): BelongsTo
    {
        return $this->belongsTo(Methodology::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<CourseStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(CourseStep::class);
    }
}
