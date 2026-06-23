<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Lesson\SessionTask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SessionTask
 */
final class SessionTaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'task_id' => $this->id,
            'ai_session_id' => $this->ai_session_id,
            'assignment_id' => $this->assignment_id,
            'task_text' => $this->task_text,
            'task_source' => $this->task_source->value,
            'status' => $this->status->value,
            'attempts' => $this->attempts,
            'hints_used' => $this->hints_used,
            'started_at' => $this->started_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
        ];
    }
}
