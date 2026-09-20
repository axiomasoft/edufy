<?php

declare(strict_types=1);

namespace Government\Domain\Showcase;

use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use InvalidArgumentException;
use SchoolOrg\Domain\Models\SchoolClass;

/**
 * Single read path for gov vitrine construction (inv. 80a).
 *
 * @phpstan-type SourceDefinition array{columns: list<string>, kind: 'daily_row'|'aggregate'}
 */
final class GovSourceRegistry
{
    /** @var array<class-string, SourceDefinition> */
    private const SOURCES = [
        SchoolAnalyticsDaily::class => [
            'columns' => ['attendance_rate', 'avg_mark'],
            'kind' => 'daily_row',
        ],
        StudentEnrollment::class => [
            'columns' => ['students_active_count', 'students_active_by_class'],
            'kind' => 'aggregate',
        ],
        SchoolClass::class => [
            'columns' => ['classes_count'],
            'kind' => 'aggregate',
        ],
        SchoolStaff::class => [
            'columns' => ['staff_active_count'],
            'kind' => 'aggregate',
        ],
    ];

    /** @var list<class-string> */
    private const PERIMETER_FORBIDDEN = [
        'AiCore\\Domain\\Models\\KnowledgeMapEntry',
        'AiCore\\Domain\\Models\\AiTask',
    ];

    /** @return array<class-string, SourceDefinition> */
    public function sources(): array
    {
        return self::SOURCES;
    }

    public function isRegistered(string $modelClass): bool
    {
        return isset(self::SOURCES[$modelClass]);
    }

    public function isPerimeterForbidden(string $modelClass): bool
    {
        return in_array($modelClass, self::PERIMETER_FORBIDDEN, true);
    }

    public function assertRegisterable(string $modelClass): void
    {
        if ($this->isPerimeterForbidden(modelClass: $modelClass)) {
            throw new InvalidArgumentException('Model is inside inv. 80 perimeter and cannot be a gov source: '.$modelClass);
        }

        if ($this->isRegistered(modelClass: $modelClass)) {
            return;
        }

        throw new InvalidArgumentException('Model is not an approved gov source: '.$modelClass);
    }

    /** @return list<string> */
    public function columnsFor(string $modelClass): array
    {
        $this->assertRegisterable(modelClass: $modelClass);

        return self::SOURCES[$modelClass]['columns'];
    }
}
