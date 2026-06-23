<?php

declare(strict_types=1);

namespace App\Models\Identity;

use App\Models\Organization\SchoolClass;
use App\Models\User\User;
use Database\Factories\Identity\StudentEnrollmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Зачисление ученика в класс. Уникально по (student, class); left_at фиксирует отчисление.
 */
#[Table(name: 'idt_student_enrollments')]
#[Fillable(['student_id', 'class_id', 'enrolled_at', 'left_at', 'is_active'])]
final class StudentEnrollment extends Model
{
    /** @use HasFactory<StudentEnrollmentFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enrolled_at' => 'date',
            'left_at' => 'date',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Зачисления конкретного ученика — повторяемый предикат каскада стирания.
     *
     * @param  Builder<StudentEnrollment>  $query
     * @return Builder<StudentEnrollment>
     */
    public function scopeForStudent(Builder $query, string $studentId): Builder
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }
}
