<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

use App\Enums\Report\ReportPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

/**
 * Валидация query родительского отчёта за период. period — строка с дефолтом 'week';
 * неподдерживаемое значение → 422 (Enum-правило). Авторизация — в контроллере
 * (GuardianGuard / owner), здесь только форма входа.
 */
final class PeriodReportRequest extends FormRequest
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
            'period' => ['sometimes', new Enum(ReportPeriod::class)],
        ];
    }

    /**
     * Разобранное окно агрегации с дефолтом 'week'. Значение уже провалидировано,
     * поэтому from() не бросит — but tryFrom гарантирует дефолт при отсутствии query.
     */
    public function period(): ReportPeriod
    {
        $raw = $this->query('period');

        if (! is_string($raw) || $raw === '') {
            return ReportPeriod::Week;
        }

        return ReportPeriod::from($raw);
    }
}
