<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionTask;

use App\Enums\Lesson\TaskSource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * Создание задачи из текста условия. Источник ограничен голосом ученика и генерацией ИИ:
 * student_photo приходит из отдельного фото-slice (распознавание VLM), а assignment — из
 * привязки к домашнему заданию, не из этой ручки ad-hoc-ввода.
 */
final class StoreSessionTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Доступ (владение сессией) проверяет контроллер; здесь — только форма.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'task_text' => ['required', 'string', 'max:5000'],
            'task_source' => [
                'required',
                new Enum(TaskSource::class),
                Rule::in([TaskSource::StudentVoice->value, TaskSource::AiGenerated->value]),
            ],
        ];
    }
}
