<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Identity\StudentProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Представление профиля ученика (US-001). id — это student_id (PK профиля = users.id).
 * name/email подтягиваются из связанного User; при отсутствии загруженной связи не выводятся.
 *
 * @mixin StudentProfile
 */
final class StudentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->student_id,
            'name' => $this->whenLoaded('student', fn () => $this->student->name),
            'email' => $this->whenLoaded('student', fn () => $this->student->email),
            'grade' => $this->grade,
            'school_id' => $this->school_id,
            'region_id' => $this->region_id,
            'optimal_session_min' => $this->optimal_session_min,
            'profile_confidence' => $this->profile_confidence,
            'total_sessions' => $this->total_sessions,
        ];
    }
}
