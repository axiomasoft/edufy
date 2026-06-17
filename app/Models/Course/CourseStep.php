<?php

declare(strict_types=1);

namespace App\Models\Course;

use App\Enums\Course\CourseStepType;
use App\Models\Education\Material;
use App\Models\Library\TextbookPage;
use Database\Factories\Course\CourseStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Атомарный шаг курса: теория/пример/задача/тест/повторение. Может ссылаться на материал и
 * конкретную страницу учебника как источник.
 */
#[Table(name: 'crs_steps')]
#[Fillable([
    'course_id', 'step_number', 'title', 'type', 'content', 'topics',
    'material_id', 'textbook_page_id', 'estimated_minutes',
])]
final class CourseStep extends Model
{
    /** @use HasFactory<CourseStepFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step_number' => 'integer',
            'type' => CourseStepType::class,
            'topics' => 'array',
            'estimated_minutes' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return BelongsTo<TextbookPage, $this>
     */
    public function textbookPage(): BelongsTo
    {
        return $this->belongsTo(TextbookPage::class);
    }
}
