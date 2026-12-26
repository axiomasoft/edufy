<?php

declare(strict_types=1);

namespace Journal\Domain\Calculation;

use InvalidArgumentException;
use Journal\Contracts\TermMarkCalculation;
use Journal\Domain\Enums\GradeScaleType;
use Journal\Domain\Enums\TermWeightingMode;
use Journal\Domain\Models\GradeScale;

/** Stateless calculator: callers supply only effective mark leaves. */
final class TermMarkCalculator
{
    /**
     * @param  list<array{value: string, numeric_value: string|null, weight: string|int|float, category_weight: string|int|float|null}>  $marks
     */
    #[\NoDiscard]
    public function term(GradeScale $scale, array $marks, string $weighting, string $rounding, string $passFailRule): TermMarkCalculation
    {
        if ($marks === []) {
            return TermMarkCalculation::noData();
        }

        if ($scale->scale_type === GradeScaleType::PassFail) {
            return $this->passFail(marks: $marks, rule: $passFailRule, config: $scale->config);
        }

        $mapping = $this->mapping(scale: $scale);
        if (in_array($scale->scale_type, [GradeScaleType::Letter, GradeScaleType::Custom], true) && $mapping === null) {
            return TermMarkCalculation::blocked('Шкала не содержит числового маппинга: требуется ручной ввод.');
        }

        $total = 0.0;
        $weights = 0.0;
        foreach ($marks as $mark) {
            $numeric = $mark['numeric_value'] === null
                ? ($mapping === null ? null : ($mapping[$mark['value']] ?? null))
                : (float) $mark['numeric_value'];
            if ($numeric === null) {
                return TermMarkCalculation::blocked('В расчёте есть оценка без числового эквивалента: требуется ручной ввод.');
            }
            $weight = match (TermWeightingMode::tryFrom($weighting)) {
                TermWeightingMode::MarkAndCategoryWeight => (float) $mark['weight'] * (float) ($mark['category_weight'] ?? 1),
                TermWeightingMode::CategoryWeightOnly => (float) ($mark['category_weight'] ?? 1),
                TermWeightingMode::SimpleAverage => 1.0,
                null => throw new InvalidArgumentException('Неизвестный режим взвешивания.'),
            };
            $total += $numeric * $weight;
            $weights += $weight;
        }
        if ($weights <= 0) {
            return TermMarkCalculation::blocked('Сумма весов должна быть положительной.');
        }

        return $this->numeric(scale: $scale, numeric: $total / $weights, rounding: $rounding, mapping: $mapping);
    }

    /** @param list<string|int|float> $numerics */
    #[\NoDiscard]
    public function year(GradeScale $scale, array $numerics, string $rounding, string $method, ?string $examNumericValue, string $examWeight): TermMarkCalculation
    {
        if ($numerics === []) {
            return TermMarkCalculation::noData();
        }

        $mapping = $this->mapping(scale: $scale);
        if (in_array($scale->scale_type, [GradeScaleType::Letter, GradeScaleType::Custom], true) && $mapping === null) {
            return TermMarkCalculation::blocked('Шкала не содержит числового маппинга: требуется ручной ввод.');
        }

        $numeric = array_sum(array_map('floatval', $numerics)) / count($numerics);
        if ($method === 'exam_weighted') {
            if ($examNumericValue === null) {
                return TermMarkCalculation::blocked('Для годовой оценки требуется экзаменационная оценка.');
            }
            $weight = (float) $examWeight;
            $numeric = $numeric * (1 - $weight) + (float) $examNumericValue * $weight;
        } elseif ($method !== 'average_of_terms') {
            throw new InvalidArgumentException('Неизвестный метод расчёта года.');
        }

        return $this->numeric(scale: $scale, numeric: $numeric, rounding: $rounding, mapping: $mapping);
    }

    /** @param array<string, float>|null $mapping */
    private function numeric(GradeScale $scale, float $numeric, string $rounding, ?array $mapping): TermMarkCalculation
    {
        $rounded = match ($rounding) {
            'round_half_up' => round($numeric, 0, PHP_ROUND_HALF_UP),
            'round_half_even' => round($numeric, 0, PHP_ROUND_HALF_EVEN),
            'truncate' => $numeric < 0 ? ceil($numeric) : floor($numeric),
            default => throw new InvalidArgumentException('Неизвестный режим округления.'),
        };
        if ($mapping !== null) {
            $values = array_keys($mapping);
            usort($values, fn (string $a, string $b): int => abs($mapping[$a] - $rounded) <=> abs($mapping[$b] - $rounded));

            return new TermMarkCalculation(value: $values[0], numericValue: number_format($numeric, 2, '.', ''));
        }

        return new TermMarkCalculation(value: (string) (int) $rounded, numericValue: number_format($numeric, 2, '.', ''));
    }

    /**
     * @param  list<array{value: string}>  $marks
     * @param  array<string, mixed>  $config
     */
    private function passFail(array $marks, string $rule, array $config): TermMarkCalculation
    {
        $passValue = $config['pass_value'] ?? 'зачёт';
        $pass = is_scalar($passValue) ? (string) $passValue : 'зачёт';
        $failValue = $config['fail_value'] ?? 'незачёт';
        $fail = is_scalar($failValue) ? (string) $failValue : 'незачёт';
        $passed = count(array_filter($marks, fn (array $mark): bool => $mark['value'] === $pass));
        $value = match ($rule) {
            'all_pass_required' => $passed === count($marks) ? $pass : $fail,
            'majority_pass' => $passed > count($marks) / 2 ? $pass : $fail,
            default => throw new InvalidArgumentException('Неизвестное правило зачёта.'),
        };

        return new TermMarkCalculation(value: $value, numericValue: null);
    }

    /** @return array<string, float>|null */
    private function mapping(GradeScale $scale): ?array
    {
        if (in_array($scale->scale_type, [GradeScaleType::Numeric5, GradeScaleType::Numeric10, GradeScaleType::Numeric100, GradeScaleType::Percent], true)) {
            return null;
        }
        $source = $scale->config['numeric_mapping'] ?? null;
        if (! is_array($source) || $source === []) {
            return null;
        }

        $mapping = [];
        foreach ($source as $value => $numeric) {
            if (! is_string($value) || ! is_numeric($numeric)) {
                return null;
            }
            $mapping[$value] = (float) $numeric;
        }

        return $mapping;
    }
}
