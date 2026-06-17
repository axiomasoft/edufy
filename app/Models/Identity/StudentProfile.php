<?php

declare(strict_types=1);

namespace App\Models\Identity;

use App\Enums\Identity\MotivationType;
use App\Models\Education\Methodology;
use App\Models\Organization\Region;
use App\Models\Organization\School;
use App\Models\User\User;
use Database\Factories\Identity\StudentProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Образовательный профиль ученика (1:1 с users, PK = student_id). Психотип, мотивация,
 * оптимальная длительность сессии, аффинити к предметам и активная методика — то, что
 * адаптирует поведение ИИ-репетитора. profile_confidence растёт с каждой сессией.
 */
#[Table(name: 'idt_student_profiles')]
#[Fillable([
    'student_id', 'school_id', 'region_id', 'grade', 'psychotype_tags', 'motivation_type',
    'optimal_session_min', 'peak_hours', 'subject_affinity', 'active_methodology_id',
    'profile_confidence', 'total_sessions', 'total_study_minutes', 'streak_days', 'last_session_at',
])]
final class StudentProfile extends Model
{
    /** @use HasFactory<StudentProfileFactory> */
    use HasFactory;

    public const CREATED_AT = null;

    protected $primaryKey = 'student_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'grade' => 'integer',
            'psychotype_tags' => 'array',
            'motivation_type' => MotivationType::class,
            'optimal_session_min' => 'integer',
            'peak_hours' => 'array',
            'subject_affinity' => 'array',
            'profile_confidence' => 'float',
            'total_sessions' => 'integer',
            'total_study_minutes' => 'integer',
            'streak_days' => 'integer',
            'last_session_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * @return BelongsTo<School, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /**
     * @return BelongsTo<Region, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * @return BelongsTo<Methodology, $this>
     */
    public function activeMethodology(): BelongsTo
    {
        return $this->belongsTo(Methodology::class, 'active_methodology_id');
    }
}
