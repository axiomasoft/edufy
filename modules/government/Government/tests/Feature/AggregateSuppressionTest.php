<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Domain\Showcase\Services\AggregateSuppressor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Database\Seeders\SetScopeLevelsSeeder;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
});

it('suppresses_cell_below_threshold_and_preserves_at_threshold', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $suppressor = app(AggregateSuppressor::class);
        $k = $suppressor->effectiveThreshold();

        $below = $suppressor->suppressRow(
            studentsActiveCount: $k - 1,
            byClass: [],
            attendanceRate: 0.9,
            avgMark: 4.5,
        );
        $at = $suppressor->suppressRow(
            studentsActiveCount: $k,
            byClass: [],
            attendanceRate: 0.9,
            avgMark: 4.5,
        );

        expect($below['students_active_count'])->toBeNull()
            ->and($below['attendance_rate'])->toBeNull()
            ->and($at['students_active_count'])->toBe($k)
            ->and($at['attendance_rate'])->not->toBeNull();
    });
});

it('secondary_suppression_blocks_differencing_attack', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $suppressor = app(AggregateSuppressor::class);
        $k = $suppressor->effectiveThreshold();

        $classA = 'class-a';
        $classB = 'class-b';
        $classC = 'class-c';
        $total = $k * 4;
        $byClass = [
            $classA => $k * 2,
            $classB => $total - ($k * 2) - ($k - 1),
            $classC => $k - 1,
        ];

        $result = $suppressor->suppressRow(
            studentsActiveCount: $total,
            byClass: $byClass,
            attendanceRate: 0.88,
            avgMark: 4.1,
        );

        expect($result['students_active_count'])->toBe($total)
            ->and($result['students_active_by_class'][$classC])->toBeNull();

        $visible = array_filter($result['students_active_by_class'], static fn (?int $v): bool => $v !== null);
        $visibleSum = array_sum($visible);
        $hiddenCount = count(array_filter($result['students_active_by_class'], static fn (?int $v): bool => $v === null));

        expect($hiddenCount)->toBeGreaterThan(1)
            ->and($total - $visibleSum)->not->toBe($k - 1);
    });
});

it('disabling_secondary_suppression_allows_differencing', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $settings = app(SettingsPort::class);
        $suppressor = new AggregateSuppressor(
            settings: $settings,
            tenant: app(TenantContext::class),
            secondarySuppressionEnabled: false,
        );
        $k = $suppressor->effectiveThreshold();

        $byClass = [
            'class-a' => $k * 2,
            'class-b' => $k * 2 - 1,
            'class-c' => $k - 1,
        ];
        $total = array_sum($byClass);

        $result = $suppressor->suppressRow(
            studentsActiveCount: $total,
            byClass: $byClass,
            attendanceRate: 0.9,
            avgMark: 4.0,
        );

        $visibleSum = array_sum(array_filter($result['students_active_by_class'], static fn (?int $v): bool => $v !== null));
        $hiddenSegments = array_keys(array_filter($result['students_active_by_class'], static fn (?int $v): bool => $v === null));

        expect($hiddenSegments)->toHaveCount(1)
            ->and($total - $visibleSum)->toBe($k - 1);
    });
});
