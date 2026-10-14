<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Domain\Showcase\Services\AggregateSuppressor;

/**
 * C2.2: replaces the legacy AggregateSuppressionTest. k comes from the platform setting gov.aggregate_suppression_k;
 * a cell below k is hidden with its rates, and secondary suppression hides a second segment so the hidden one cannot
 * be recovered by differencing (disabled, exactly the small cell is recoverable — the negative ritual).
 */
final class AggregateSuppressorTest extends ServiceTestCase
{
    private const int K = 5;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = $this->createMock(SettingsPort::class);
        $settings->method('resolve')->willReturnCallback(fn (string $key): ?int => $key === 'gov.aggregate_suppression_k' ? self::K : null);
        $this->app->instance(SettingsPort::class, $settings);
    }

    public function test_hides_a_cell_below_k_with_its_rates_and_keeps_one_at_k(): void
    {
        $suppressor = app(AggregateSuppressor::class);
        $this->assertSame(self::K, $this->platform(fn () => $suppressor->effectiveThreshold()));
        $below = $this->platform(fn () => $suppressor->suppressRow(studentsActiveCount: self::K - 1, byClass: [], attendanceRate: 0.9, avgMark: 4.5));
        $at = $this->platform(fn () => $suppressor->suppressRow(studentsActiveCount: self::K, byClass: [], attendanceRate: 0.9, avgMark: 4.5));

        $this->assertNull($below['students_active_count']);
        $this->assertNull($below['attendance_rate']);
        $this->assertSame(self::K, $at['students_active_count']);
        $this->assertNotNull($at['attendance_rate']);
    }

    public function test_secondary_suppression_blocks_differencing_and_disabling_it_reopens_the_attack(): void
    {
        $byClass = ['class-a' => self::K * 2, 'class-b' => self::K * 2 - 1, 'class-c' => self::K - 1];
        $total = array_sum($byClass);

        $secured = $this->platform(fn () => app(AggregateSuppressor::class)->suppressRow(studentsActiveCount: $total, byClass: $byClass, attendanceRate: 0.88, avgMark: 4.1));
        $hidden = array_keys(array_filter($secured['students_active_by_class'], static fn (?int $v): bool => $v === null));
        $this->assertSame($total, $secured['students_active_count']);
        $this->assertContains('class-c', $hidden);
        $this->assertGreaterThan(1, count($hidden));
        $this->assertNotSame(self::K - 1, $total - array_sum(array_filter($secured['students_active_by_class'], static fn (?int $v): bool => $v !== null)));

        $open = $this->platform(fn () => (new AggregateSuppressor(settings: app(SettingsPort::class), tenant: app(TenantContext::class), secondarySuppressionEnabled: false))
            ->suppressRow(studentsActiveCount: $total, byClass: $byClass, attendanceRate: 0.9, avgMark: 4.0));
        $this->assertSame(['class-c'], array_keys(array_filter($open['students_active_by_class'], static fn (?int $v): bool => $v === null)));
        $this->assertSame(self::K - 1, $total - array_sum(array_filter($open['students_active_by_class'], static fn (?int $v): bool => $v !== null)));
    }

    private function platform(\Closure $run): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $run);
    }
}
