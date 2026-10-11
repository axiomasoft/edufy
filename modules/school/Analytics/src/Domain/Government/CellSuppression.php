<?php

declare(strict_types=1);

namespace Analytics\Domain\Government;

/**
 * C1.2: small-cell suppression applied by the school BEFORE facts leave for Government (the published ministry vitrine).
 * Primary: a non-zero count below min_cell becomes null. Secondary: while exactly one hidden segment is deducible from
 * the total minus the visible segments (and below min_cell), also hide the visible segment with the smallest key.
 * Rates over a suppressed or empty cohort are null (a rate over one or two students identifies them).
 * Same rule as Government's AggregateSuppressor, so re-applying it there is a no-op.
 */
final class CellSuppression
{
    /**
     * @param  array<string, int>  $segments
     * @return array{total: ?int, segments: array<string, ?int>, rates_suppressed: bool, cells: list<string>}
     */
    public static function apply(int $total, array $segments, int $minCell): array
    {
        $visibleTotal = self::primary($total, $minCell);
        $hidden = [];
        ksort($segments, SORT_STRING);
        foreach ($segments as $key => $count) {
            $hidden[(string) $key] = self::primary($count, $minCell);
        }
        while ($visibleTotal !== null && self::singleDeducible($visibleTotal, $hidden, $minCell)) {
            $candidate = null;
            foreach ($hidden as $key => $value) {
                if ($value !== null) {
                    $candidate = $key;
                    break;
                }
            }
            if ($candidate === null) {
                break;
            }
            $hidden[$candidate] = null;
        }
        $cells = $visibleTotal === null ? ['total'] : [];
        foreach ($hidden as $key => $value) {
            if ($value === null) {
                $cells[] = 'segment:'.$key;
            }
        }

        return ['total' => $visibleTotal, 'segments' => $hidden, 'rates_suppressed' => $visibleTotal === null || $visibleTotal === 0, 'cells' => $cells];
    }

    private static function primary(int $value, int $minCell): ?int
    {
        return $value === 0 || $value >= $minCell ? $value : null;
    }

    /** @param array<string, ?int> $segments */
    private static function singleDeducible(int $total, array $segments, int $minCell): bool
    {
        $hidden = 0;
        $visibleSum = 0;
        foreach ($segments as $value) {
            $value === null ? $hidden++ : $visibleSum += $value;
        }
        $deduced = $total - $visibleSum;

        return $hidden === 1 && $deduced >= 0 && $deduced < $minCell;
    }
}
