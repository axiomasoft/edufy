<?php

declare(strict_types=1);

use Analytics\Domain\Government\CellSuppression;

/** C1.2: school-side suppression boundary (min_cell) before facts leave for Government. */
it('hides a non-zero cell below min_cell and keeps one at min_cell', function (): void {
    $r = CellSuppression::apply(14, ['a' => 4, 'b' => 5, 'c' => 5], 5);

    expect($r['segments'])->toBe(['a' => null, 'b' => null, 'c' => 5])
        ->and($r['total'])->toBe(14)
        ->and($r['cells'])->toBe(['segment:a', 'segment:b'])
        ->and($r['rates_suppressed'])->toBeFalse();
});

it('adds a secondary cell so the hidden one cannot be deduced from the total', function (): void {
    $r = CellSuppression::apply(25, ['a' => 2, 'b' => 10, 'c' => 13], 5);

    expect($r['segments'])->toBe(['a' => null, 'b' => null, 'c' => 13]);
});

it('suppresses a small cohort total together with its rates', function (): void {
    $r = CellSuppression::apply(3, ['a' => 3], 5);

    expect($r['total'])->toBeNull()->and($r['segments'])->toBe(['a' => null])
        ->and($r['rates_suppressed'])->toBeTrue()->and($r['cells'])->toBe(['total', 'segment:a']);
});

it('returns an empty cohort as zero without rates', function (): void {
    $r = CellSuppression::apply(0, [], 5);

    expect($r)->toBe(['total' => 0, 'segments' => [], 'rates_suppressed' => true, 'cells' => []]);
});

it('keeps zero cells visible (zero identifies nobody)', function (): void {
    expect(CellSuppression::apply(10, ['a' => 0, 'b' => 10], 5)['segments'])->toBe(['a' => 0, 'b' => 10]);
});
