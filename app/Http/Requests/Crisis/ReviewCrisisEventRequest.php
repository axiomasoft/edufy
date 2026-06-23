<?php

declare(strict_types=1);

namespace App\Http\Requests\Crisis;

use App\Enums\AI\CrisisVerdict;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Вынесение вердикта ручного ревью кризис-события (F-SAFE-1). Авторизацию (только супер-админ)
 * решает контроллер через AzGuard-роль, поэтому здесь authorize() пропускает — валидируем
 * только форму: вердикт из CrisisVerdict + необязательная заметка ревьюера.
 */
final class ReviewCrisisEventRequest extends FormRequest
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
            'verdict' => ['required', Rule::in(CrisisVerdict::values())],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function verdict(): CrisisVerdict
    {
        return CrisisVerdict::from($this->string('verdict')->value());
    }

    public function notes(): ?string
    {
        $notes = $this->input('notes');

        return $notes === null ? null : (string) $notes;
    }
}
