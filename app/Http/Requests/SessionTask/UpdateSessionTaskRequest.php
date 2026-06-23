<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionTask;

use App\Enums\Lesson\TaskStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

/**
 * Правка задачи: уточнение текста условия (F-TASK-2) и/или смена статуса.
 * Легальность самого перехода (граф in_progress -> solved|abandoned|needs_review) проверяет
 * Action на текущем состоянии задачи — здесь валидируем только форму отдельных полей.
 */
final class UpdateSessionTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'task_text' => ['sometimes', 'string', 'max:5000'],
            'status' => ['sometimes', new Enum(TaskStatus::class)],
            'attempts' => ['sometimes', 'integer', 'min:0'],
            'hints_used' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
