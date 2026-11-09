<?php

declare(strict_types=1);

namespace Journal\Application\Marks;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\GradeScale;

final readonly class MarkValueValidator
{
    public function __construct(private TenantContext $tenant) {}

    public function numericValue(string $scaleId, string $value): ?string
    {
        $scale = GradeScale::query()->find($scaleId)
            ?? $this->tenant->runFor(TenantKey::platform(), operation: fn () => GradeScale::query()->find($scaleId))
            ?? throw new JournalException('Шкала недоступна.');
        if (! $scale->is_active || $value === '' || strlen($value) > 10) {
            throw new JournalException('Недопустимое значение оценки.');
        }
        $config = $scale->config;
        $allowedValues = $config['values'] ?? null;
        if (is_array($allowedValues)) {
            $normalized = [];
            foreach ($allowedValues as $allowedValue) {
                if (! is_scalar($allowedValue)) {
                    throw new JournalException('Значение отсутствует в шкале.');
                }
                $normalized[] = (string) $allowedValue;
            }
            if (! in_array($value, $normalized, true)) {
                throw new JournalException('Значение отсутствует в шкале.');
            }
        }
        if (in_array($scale->scale_type->value, ['numeric_5', 'numeric_10', 'numeric_100', 'percent'], true)) {
            if (! preg_match('/^\d{1,4}(?:\.\d{1,2})?$/D', $value)
                || isset($config['min']) && (float) $value < $config['min']
                || isset($config['max']) && (float) $value > $config['max']) {
                throw new JournalException('Числовая оценка выходит за границы шкалы.');
            }

            return $value;
        }

        return null;
    }
}
