<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Showcase\GovColumnAllowlist;
use Government\Domain\Showcase\GovContingentColumnAllowlist;
use Government\Domain\Showcase\Services\AggregateSuppressor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Database\Seeders\SetScopeLevelsSeeder;

uses(RefreshDatabase::class)->group('GovernmentInvariants');

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
});

describe('GovernmentInvariants inv 82', function (): void {
    it('both vitrine tables expose only allowlisted columns', function (): void {
        $statsColumns = Schema::getColumnListing((new GovMinistrySchoolStatsDaily)->getTable());
        $contingentColumns = Schema::getColumnListing((new GovSchoolContingentSnapshot)->getTable());

        expect($statsColumns)->not->toBeEmpty()
            ->and($contingentColumns)->not->toBeEmpty();

        foreach ($statsColumns as $column) {
            expect(fn () => GovColumnAllowlist::assertAllowed(column: $column))->not->toThrow(InvalidArgumentException::class);
        }
        foreach ($contingentColumns as $column) {
            expect(fn () => GovContingentColumnAllowlist::assertAllowed(column: $column))->not->toThrow(InvalidArgumentException::class);
        }
    });

    it('suppressor enforces k-threshold and secondary differencing guard', function (): void {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $suppressor = app(AggregateSuppressor::class);
            $k = $suppressor->effectiveThreshold();

            $below = $suppressor->suppressRow(
                studentsActiveCount: $k - 1,
                byClass: [],
                attendanceRate: 0.9,
                avgMark: 4.5,
            );
            expect($below['students_active_count'])->toBeNull();

            $byClass = ['a' => $k * 2, 'b' => $k - 1, 'c' => $k * 2 - 1];
            $total = array_sum($byClass);
            $row = $suppressor->suppressRow(
                studentsActiveCount: $total,
                byClass: $byClass,
                attendanceRate: 0.88,
                avgMark: 4.0,
            );
            expect($row['students_active_by_class']['b'])->toBeNull();
        });
    });

    it('registers explicit retain verdicts for both gov vitrines in the lifecycle registry', function (): void {
        $registry = app(DataLifecycleRegistry::class);

        foreach ([GovMinistrySchoolStatsDaily::class, GovSchoolContingentSnapshot::class] as $model) {
            expect($registry->erasureFor(model: $model)->erase(subjectUserId: '00000000-0000-4000-8000-000000000001')->action)
                ->toBe('retain');
        }
    });

    it('negative ritual: disabling secondary suppression exposes differencing leakage', function (): void {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $settings = app(SettingsPort::class);
            $suppressor = new AggregateSuppressor(
                settings: $settings,
                tenant: app(TenantContext::class),
                secondarySuppressionEnabled: false,
            );
            $k = $suppressor->effectiveThreshold();
            $byClass = ['a' => $k * 2, 'b' => $k * 2 - 1, 'c' => $k - 1];
            $result = $suppressor->suppressRow(
                studentsActiveCount: array_sum($byClass),
                byClass: $byClass,
                attendanceRate: 0.9,
                avgMark: 4.0,
            );

            $visibleSum = array_sum(array_filter($result['students_active_by_class'], static fn (?int $v): bool => $v !== null));
            $hiddenSegments = array_keys(array_filter($result['students_active_by_class'], static fn (?int $v): bool => $v === null));

            expect($hiddenSegments)->toHaveCount(1)
                ->and(array_sum($byClass) - $visibleSum)->toBe($k - 1);
        });
    });
});
