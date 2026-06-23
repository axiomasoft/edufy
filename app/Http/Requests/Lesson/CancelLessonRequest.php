<?php

declare(strict_types=1);

namespace App\Http\Requests\Lesson;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Отмена урока родителем. Авторизация (опекунство по lesson->student_id) проверяется
 * в контроллере через GuardianGuard — здесь только форма: необязательный комментарий причины.
 */
final class CancelLessonRequest extends FormRequest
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
            'missed_comment' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function missedComment(): ?string
    {
        $comment = $this->validated('missed_comment');

        return $comment === null ? null : (string) $comment;
    }
}
