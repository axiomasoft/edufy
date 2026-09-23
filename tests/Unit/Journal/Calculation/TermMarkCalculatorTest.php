<?php

declare(strict_types=1);

use Journal\Domain\Calculation\TermMarkCalculator;
use Journal\Domain\Models\GradeScale;

function numericScale(): GradeScale
{
    return new GradeScale(['scale_type' => 'numeric_5', 'config' => ['values' => ['1', '2', '3', '4', '5']]]);
}

it('reproduces the canonical term and year control vector', function (): void {
    $calculator = new TermMarkCalculator;
    $termOne = $calculator->term(
        scale: numericScale(),
        marks: [
            ['value' => '4', 'numeric_value' => '4', 'weight' => 1, 'category_weight' => 1],
            ['value' => '5', 'numeric_value' => '5', 'weight' => 1, 'category_weight' => 1],
            ['value' => '5', 'numeric_value' => '5', 'weight' => 1, 'category_weight' => 1],
            ['value' => '4', 'numeric_value' => '4', 'weight' => 1, 'category_weight' => 3],
        ],
        weighting: 'mark_and_category_weight',
        rounding: 'round_half_up',
        passFailRule: 'all_pass_required',
    );
    $termTwo = $calculator->term(
        scale: numericScale(),
        marks: [
            ['value' => '4', 'numeric_value' => '4', 'weight' => 1, 'category_weight' => 1],
            ['value' => '5', 'numeric_value' => '5', 'weight' => 1, 'category_weight' => 1],
            ['value' => '5', 'numeric_value' => '5', 'weight' => 1, 'category_weight' => 1],
            ['value' => '5', 'numeric_value' => '5', 'weight' => 1, 'category_weight' => 3],
        ],
        weighting: 'mark_and_category_weight',
        rounding: 'round_half_up',
        passFailRule: 'all_pass_required',
    );
    $average = $calculator->year(scale: numericScale(), numerics: [$termOne->numericValue, $termTwo->numericValue], rounding: 'round_half_up', method: 'average_of_terms', examNumericValue: null, examWeight: '0.2');
    $exam = $calculator->year(scale: numericScale(), numerics: [$termOne->numericValue, $termTwo->numericValue], rounding: 'round_half_up', method: 'exam_weighted', examNumericValue: '4', examWeight: '0.2');

    expect($termOne->numericValue)->toBe('4.33')->and($termOne->value)->toBe('4')
        ->and($termTwo->numericValue)->toBe('4.83')->and($termTwo->value)->toBe('5')
        ->and($average->numericValue)->toBe('4.58')->and($average->value)->toBe('5')
        ->and($exam->numericValue)->toBe('4.46')->and($exam->value)->toBe('4');
});

it('applies all weighting modes and never averages pass fail values', function (): void {
    $calculator = new TermMarkCalculator;
    $marks = [
        ['value' => '2', 'numeric_value' => '2', 'weight' => 3, 'category_weight' => 1],
        ['value' => '5', 'numeric_value' => '5', 'weight' => 1, 'category_weight' => 4],
    ];
    $weighted = $calculator->term(scale: numericScale(), marks: $marks, weighting: 'mark_and_category_weight', rounding: 'round_half_up', passFailRule: 'all_pass_required');
    $category = $calculator->term(scale: numericScale(), marks: $marks, weighting: 'category_weight_only', rounding: 'round_half_up', passFailRule: 'all_pass_required');
    $simple = $calculator->term(scale: numericScale(), marks: $marks, weighting: 'simple_average', rounding: 'round_half_up', passFailRule: 'all_pass_required');
    $passFail = new GradeScale(['scale_type' => 'pass_fail', 'config' => ['pass_value' => 'pass', 'fail_value' => 'fail']]);

    expect([$weighted->numericValue, $category->numericValue, $simple->numericValue])->toHaveCount(3)->each->toBeString()
        ->and(count(array_unique([$weighted->numericValue, $category->numericValue, $simple->numericValue])))->toBe(3)
        ->and($calculator->term(scale: $passFail, marks: [['value' => 'pass', 'numeric_value' => null, 'weight' => 1, 'category_weight' => 1], ['value' => 'fail', 'numeric_value' => null, 'weight' => 1, 'category_weight' => 1]], weighting: 'simple_average', rounding: 'round_half_up', passFailRule: 'all_pass_required')->value)->toBe('fail')
        ->and($calculator->term(scale: $passFail, marks: [['value' => 'pass', 'numeric_value' => null, 'weight' => 1, 'category_weight' => 1], ['value' => 'pass', 'numeric_value' => null, 'weight' => 1, 'category_weight' => 1], ['value' => 'fail', 'numeric_value' => null, 'weight' => 1, 'category_weight' => 1]], weighting: 'simple_average', rounding: 'round_half_up', passFailRule: 'majority_pass')->value)->toBe('pass');
});

it('blocks a letter scale without a numeric mapping', function (): void {
    $calculator = new TermMarkCalculator;
    $scale = new GradeScale(['scale_type' => 'letter', 'config' => ['values' => ['A', 'B']]]);
    $result = $calculator->term(scale: $scale, marks: [['value' => 'A', 'numeric_value' => null, 'weight' => 1, 'category_weight' => 1]], weighting: 'simple_average', rounding: 'round_half_up', passFailRule: 'all_pass_required');
    $year = $calculator->year(scale: $scale, numerics: ['4.50'], rounding: 'round_half_up', method: 'average_of_terms', examNumericValue: null, examWeight: '0.2');

    expect($result->requiresManualInput)->toBeTrue()->and($result->reason)->toContain('ручной ввод')
        ->and($year->requiresManualInput)->toBeTrue()->and($year->reason)->toContain('ручной ввод');
});
