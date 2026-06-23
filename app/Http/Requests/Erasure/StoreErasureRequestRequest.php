<?php

declare(strict_types=1);

namespace App\Http\Requests\Erasure;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Валидация приёма запроса на удаление ПД ученика (Right-to-Erasure, BRD §7.4).
 *
 * Тело запроса намеренно пустое: что именно стирать — определяет каскад по student_id из
 * маршрута, а не клиент. Подтверждение личности (re-auth / 2FA, Security_Design) здесь НЕ
 * проверяется — Sanctum в проекте не подключён, отдельного 2FA-механизма нет (см. open_questions).
 *
 * Владение учеником проверяет GuardianGuard в контроллере — здесь только формат.
 */
final class StoreErasureRequestRequest extends FormRequest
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
        return [];
    }
}
