<?php

declare(strict_types=1);

namespace App\Http\Requests\Session;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Старт ИИ-сессии. Авторизация (роль + владение) проверяется в контроллере/политике,
 * здесь только форма входных данных. subject в MVP ограничен математикой.
 */
final class StartSessionRequest extends FormRequest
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
            'student_id' => ['required', 'uuid', Rule::exists('users', 'id')],
            'subject' => ['required', 'string', Rule::in(['mathematics'])],
        ];
    }

    public function studentId(): string
    {
        return (string) $this->validated('student_id');
    }
}
