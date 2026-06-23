<?php

declare(strict_types=1);

namespace App\Http\Requests\Consent;

use App\Enums\Identity\ConsentType;
use App\Support\Authorization\ApiError;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

/**
 * Валидация выдачи/отзыва согласия. policy_version проверяется отдельно от формата:
 * сначала строка обязательна, затем — что она совпадает с текущей редакцией политики.
 * Несовпадение — это не «ошибка ввода», а попытка подписаться под чужим текстом, поэтому
 * отдаём отдельный 422 с кодом POLICY_VERSION_OUTDATED, а не обычную ошибку валидации.
 */
final class StoreConsentRequest extends FormRequest
{
    /**
     * Авторизацию владения учеником делает GuardianGuard в контроллере — здесь только формат.
     */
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
            'type' => ['required', new Enum(ConsentType::class)],
            'granted' => ['required', 'boolean'],
            'policy_version' => ['required', 'string', 'max:20'],
        ];
    }

    /**
     * После успешной валидации формата сверяем версию политики с актуальной.
     */
    protected function passedValidation(): void
    {
        $current = (string) config('edufy.consent.current_policy_version');

        if ($this->string('policy_version')->value() !== $current) {
            throw new ApiError(
                statusCode: 422,
                errorCode: 'POLICY_VERSION_OUTDATED',
                message: "Версия политики устарела. Актуальная: {$current}.",
            );
        }
    }

    public function consentType(): ConsentType
    {
        return ConsentType::from($this->string('type')->value());
    }

    public function isGranted(): bool
    {
        return $this->boolean('granted');
    }

    public function policyVersion(): string
    {
        return $this->string('policy_version')->value();
    }
}
