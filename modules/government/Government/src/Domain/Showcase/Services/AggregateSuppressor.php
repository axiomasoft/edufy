<?php

declare(strict_types=1);

namespace Government\Domain\Showcase\Services;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Application\Ports\Platform\SettingsPort;

/**
 * Two-level aggregate suppression for gov vitrine (internal platform risk measure, not a legal norm).
 *
 * Secondary rule: while exactly one suppressed segment count is deducible from the published total
 * minus visible segments, additionally suppress the visible segment with the lexicographically
 * smallest key (deterministic tie-break).
 */
final class AggregateSuppressor
{
    public function __construct(
        private SettingsPort|\Closure|null $settings = null,
        private TenantContext|\Closure|null $tenant = null,
        public bool $secondarySuppressionEnabled = true,
    ) {}

    public function effectiveThreshold(): int
    {
        RuntimeOwnerAdmission::requireFor('government.aggregate.settings', null);

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function (): int {
            $value = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'gov.aggregate_suppression_k', scopeIds: []);
            if (! is_int($value) && ! (is_string($value) && is_numeric($value))) {
                return 0;
            }

            return (int) $value;
        });
    }

    /**
     * @param  array<string, int|null>  $byClass
     * @return array{students_active_count: ?int, students_active_by_class: array<string, int|null>, attendance_rate: mixed, avg_mark: mixed}
     */
    public function suppressRow(
        ?int $studentsActiveCount,
        array $byClass,
        mixed $attendanceRate,
        mixed $avgMark,
    ): array {
        RuntimeOwnerAdmission::requireFor('government.aggregate.settings', null);
        $k = $this->effectiveThreshold();

        $total = $this->primarySuppressCount(value: $studentsActiveCount, threshold: $k);
        $segments = [];
        foreach ($byClass as $classKey => $count) {
            $segments[(string) $classKey] = $this->primarySuppressCount(value: $count, threshold: $k);
        }

        if ($this->secondarySuppressionEnabled) {
            $segments = $this->applySecondarySuppression(total: $total, segments: $segments, threshold: $k);
        }

        $ratesSuppressed = $total === null;

        return [
            'students_active_count' => $total,
            'students_active_by_class' => $segments,
            'attendance_rate' => $ratesSuppressed ? null : $attendanceRate,
            'avg_mark' => $ratesSuppressed ? null : $avgMark,
        ];
    }

    private function primarySuppressCount(?int $value, int $threshold): ?int
    {
        if ($value === null) {
            return null;
        }

        if ($value === 0) {
            return 0;
        }

        if ($value < $threshold) {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, int|null>  $segments
     * @return array<string, int|null>
     */
    private function applySecondarySuppression(?int $total, array $segments, int $threshold): array
    {
        if ($total === null) {
            return $segments;
        }

        while ($this->singleHiddenSegmentDeducible(total: $total, segments: $segments, threshold: $threshold)) {
            $candidate = $this->pickSecondaryCandidate(segments: $segments);
            if ($candidate === null) {
                break;
            }
            $segments[$candidate] = null;
        }

        return $segments;
    }

    /**
     * @param  array<string, int|null>  $segments
     */
    private function singleHiddenSegmentDeducible(?int $total, array $segments, int $threshold): bool
    {
        $hiddenKeys = [];
        $visibleSum = 0;
        foreach ($segments as $key => $value) {
            if ($value === null) {
                $hiddenKeys[] = $key;

                continue;
            }
            $visibleSum += $value;
        }

        if (count($hiddenKeys) !== 1) {
            return false;
        }

        $deduced = $total - $visibleSum;

        return $deduced >= 0 && $deduced < $threshold;
    }

    /**
     * @param  array<string, int|null>  $segments
     */
    private function pickSecondaryCandidate(array $segments): ?string
    {
        $visibleKeys = [];
        foreach ($segments as $key => $value) {
            if ($value !== null) {
                $visibleKeys[] = (string) $key;
            }
        }

        if ($visibleKeys === []) {
            return null;
        }

        sort($visibleKeys, SORT_STRING);

        return $visibleKeys[0];
    }
}
