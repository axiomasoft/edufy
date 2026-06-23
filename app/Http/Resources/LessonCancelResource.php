<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Lesson\Lesson;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ответ на отмену урока: итоговый статус, причина и комментарий. Поля заполнены
 * CancelLessonAction (status=cancelled, missed_reason=cancelled_by_parent).
 *
 * @mixin Lesson
 */
final class LessonCancelResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'missed_reason' => $this->missed_reason?->value,
            'missed_comment' => $this->missed_comment,
        ];
    }
}
