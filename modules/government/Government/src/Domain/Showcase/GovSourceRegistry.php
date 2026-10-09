<?php

declare(strict_types=1);

namespace Government\Domain\Showcase;

use InvalidArgumentException;

/**
 * Single read path for gov vitrine construction (inv. 80a).
 * A2.5: sources are logical school read-model ids (the school-owned GovernmentSchoolFacts capability), not school model classes.
 *
 * @phpstan-type SourceDefinition array{columns: list<string>, kind: 'daily_row'|'aggregate'}
 */
final class GovSourceRegistry
{
    /** Logical sources read by the daily dashboard row. */
    public const DAILY_SOURCES = ['school.analytics_daily', 'school.student_enrollment', 'school.class', 'school.staff'];

    /** @var array<string, SourceDefinition> */
    private const SOURCES = [
        'school.analytics_daily' => [
            'columns' => ['attendance_rate', 'avg_mark'],
            'kind' => 'daily_row',
        ],
        'school.student_enrollment' => [
            'columns' => ['students_active_count', 'students_active_by_class'],
            'kind' => 'aggregate',
        ],
        'school.class' => [
            'columns' => ['classes_count'],
            'kind' => 'aggregate',
        ],
        'school.staff' => [
            'columns' => ['staff_active_count'],
            'kind' => 'aggregate',
        ],
    ];

    private const PERIMETER_PREFIX = 'AiCore\\Domain\\Models\\';

    /** @return array<string, SourceDefinition> */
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
        return str_starts_with($modelClass, self::PERIMETER_PREFIX);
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
