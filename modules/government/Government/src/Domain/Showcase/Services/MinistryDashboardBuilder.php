<?php

declare(strict_types=1);

namespace Government\Domain\Showcase\Services;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Domain\Showcase\GovColumnAllowlist;
use Government\Domain\Showcase\GovSourceRegistry;
use Government\Infrastructure\Composition\GovernmentAdmission;

final readonly class MinistryDashboardBuilder
{
    public function __construct(
        private GovSourceRegistry|\Closure|null $registry = null,
        private JurisdictionFilter|\Closure|null $jurisdiction = null,
        private AggregateSuppressor|\Closure|null $suppressor = null,
        private TenantContext|\Closure|null $tenant = null,
        private GovernmentSchoolFacts|\Closure|null $schoolFacts = null,
    ) {
        GovernmentAdmission::require('government.school.daily_projection');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function buildRow(string $ministryId, string $schoolId, DateTimeImmutable $date): ?array
    {
        GovernmentAdmission::require('government.school.daily_projection');
        $day = $date->format('Y-m-d');
        if (! $this->jurisdiction()->schoolInMinistryOn(ministryId: $ministryId, schoolId: $schoolId, date: $day)) {
            return null;
        }

        $build = function () use ($ministryId, $schoolId, $day): array {
            foreach (GovSourceRegistry::DAILY_SOURCES as $source) {
                $this->registry()->assertRegisterable(modelClass: $source);
            }

            $facts = GovernmentAdmission::resolve($this->schoolFacts, GovernmentSchoolFacts::class)->dailyFacts(schoolId: $schoolId, day: $day);
            $byClass = $facts['students_active_by_class'];
            // C1.2: the school sends its (already suppressed) total; summing suppressed segments would undercount.
            $studentsActive = array_key_exists('students_active_count', $facts) ? $facts['students_active_count'] : array_sum($byClass);
            $classesCount = $facts['classes_count'];
            $staffActive = $facts['staff_active_count'];

            $suppressed = $this->suppressor()->suppressRow(
                studentsActiveCount: $studentsActive,
                byClass: $byClass,
                attendanceRate: $facts['attendance_rate'],
                avgMark: $facts['avg_mark'],
            );

            $payload = GovColumnAllowlist::filterPayload([
                'ministry_id' => $ministryId,
                'school_id' => $schoolId,
                'date' => $day,
                'attendance_rate' => $suppressed['attendance_rate'],
                'avg_mark' => $suppressed['avg_mark'],
                'students_active_count' => $suppressed['students_active_count'],
                'students_active_by_class' => $suppressed['students_active_by_class'],
                'classes_count' => $classesCount,
                'staff_active_count' => $staffActive,
                'source_provenance' => $facts['source_provenance'] ?? null,
            ]);

            return $payload;
        };

        try {
            if ($this->tenant()->key()->storedId() === $schoolId) {
                return $build();
            }
        } catch (\LogicException) {
        }

        return $this->tenant()->runFor(new TenantKey('school', $schoolId), $build);
    }

    private function registry(): GovSourceRegistry
    {
        return GovernmentAdmission::resolve($this->registry, GovSourceRegistry::class);
    }

    private function jurisdiction(): JurisdictionFilter
    {
        return GovernmentAdmission::resolve($this->jurisdiction, JurisdictionFilter::class);
    }

    private function suppressor(): AggregateSuppressor
    {
        return GovernmentAdmission::resolve($this->suppressor, AggregateSuppressor::class);
    }

    private function tenant(): TenantContext
    {
        return GovernmentAdmission::resolve($this->tenant, TenantContext::class);
    }
}
