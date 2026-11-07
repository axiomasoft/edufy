<?php

declare(strict_types=1);

namespace Analytics\Tests\Unit\Government;

use Analytics\Contracts\GovernmentSchoolFacts;
use Analytics\Infrastructure\Government\AuthoritativeSchoolFactsService;
use Analytics\Tests\Support\SyntheticAuthoritativeSchoolFactsAuthority;
use Contingent\Contracts\ContingentReportingCaptureChangesReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use InvalidArgumentException;
use Journal\Contracts\JournalReportingCaptureChangesReader;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Contracts\SchoolReportingCaptureChangesReader;

final class GovernmentAnnualReportSourceTest extends TestCase
{
    public function test_source_session_v2_cursor_binding_page_limits_and_idempotency_conflict_detection(): void
    {
        $schoolA = '01920000-0000-7000-8000-000000000101';
        $schoolB = '01920000-0000-7000-8000-000000000102';
        $epoch = '01920000-0000-7000-8000-000000000999';
        $cursor = '10';

        $capture = new class($epoch, $cursor) implements ReportingCapture
        {
            public function __construct(public string $epoch, public string $cursor) {}

            public function lockBeforeMutation(): void {}

            public function capture(): ReportingCaptureCut
            {
                return new ReportingCaptureCut($this->epoch, $this->cursor);
            }
        };

        $schoolChanges = new class($schoolA, $schoolB) implements SchoolReportingCaptureChangesReader
        {
            public function __construct(private string $a, private string $b) {}

            public function changesBetween(string $epoch, string $afterCursor, string $throughCursor, ?string $schoolId = null): array
            {
                return [];
            }

            public function schools(?string $schoolId = null, ?string $afterSchoolId = null, int $limit = 128): array
            {
                $all = [
                    ['school_id' => $this->a, 'is_active' => true],
                    ['school_id' => $this->b, 'is_active' => true],
                ];
                if ($schoolId !== null) {
                    $all = array_values(array_filter($all, static fn (array $r): bool => $r['school_id'] === $schoolId));
                }
                if ($afterSchoolId !== null) {
                    $all = array_values(array_filter($all, static fn (array $r): bool => $r['school_id'] > $afterSchoolId));
                }

                return array_slice($all, 0, $limit);
            }
        };

        $contingentChanges = new class implements ContingentReportingCaptureChangesReader
        {
            public function changesBetween(string $epoch, string $afterCursor, string $throughCursor, ?string $schoolId = null): array
            {
                return [];
            }
        };

        $journalChanges = new class implements JournalReportingCaptureChangesReader
        {
            public function changesBetween(string $epoch, string $afterCursor, string $throughCursor, ?string $schoolId = null): array
            {
                return [];
            }
        };

        $facts = new class implements GovernmentSchoolFacts
        {
            public function dailyFacts(string $schoolId, string $day): array
            {
                return [
                    'attendance_rate' => '0.9500',
                    'avg_mark' => '4.50',
                    'students_active_by_class' => [],
                    'classes_count' => 1,
                    'staff_active_count' => 5,
                ];
            }

            public function academicYearOn(string $schoolId, string $date): ?array
            {
                return ['id' => '01920000-0000-7000-8000-0000000005a1', 'name' => '2025/2026', 'starts_on' => '2025-09-01'];
            }

            public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
            {
                return ['students_total' => 20, 'students_by_grade' => ['1' => 20], 'admissions_count' => 2, 'withdrawals_count' => 0, 'graduates_count' => 0, 'staff_total' => 5];
            }

            public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
            {
                return ['certificates_issued_count' => 5, 'certificates_with_honors_count' => 1, 'staff_by_category' => []];
            }
        };

        $authority = new SyntheticAuthoritativeSchoolFactsAuthority;
        $authority->setSchoolOpeningBaseline($schoolA, '2025-09-01');
        $authority->setSchoolOpeningBaseline($schoolB, '2025-09-01');
        $authority->closeAllAnnualPeriods($schoolA, '2026-06-30', $capture->capture());
        $authority->closeAllAnnualPeriods($schoolB, '2026-06-30', $capture->capture());

        $tenant = new class implements TenantContext
        {
            private ?TenantKey $current = null;

            public function key(): TenantKey
            {
                return $this->current ?? TenantKey::platform();
            }

            public function isPlatform(): bool
            {
                return $this->key()->isPlatform();
            }

            public function assertKey(TenantKey $key): void {}

            public function runFor(TenantKey $key, callable $operation): mixed
            {
                $prev = $this->current;
                $this->current = $key;
                try {
                    return $operation();
                } finally {
                    $this->current = $prev;
                }
            }

            public function clear(): void
            {
                $this->current = null;
            }
        };

        $service = new AuthoritativeSchoolFactsService(
            tenant: $tenant,
            capture: $capture,
            schoolChanges: $schoolChanges,
            contingentChanges: $contingentChanges,
            journalChanges: $journalChanges,
            facts: $facts,
            authority: $authority,
        );

        $generationId = '01920000-0000-7000-8000-000000000301';
        $selection = [
            'kind' => 'annual',
            'from' => '2026-06-30',
            'to' => '2026-06-30',
            'school_id' => null,
            'form_version' => '483/2025-09-16',
            'algorithm_version' => 'oo1-483-v2',
            'min_cell' => 1,
        ];

        $opened = $service->open('government', 'req-1', $generationId, $selection);
        $replayed = $service->open('government', 'req-1', $generationId, $selection);
        self::assertSame($opened['session_id'], $replayed['session_id']);

        try {
            $service->open('government', 'req-1', $generationId, [...$selection, 'to' => '2026-07-01']);
            self::fail('Expected idempotency_payload_mismatch on conflicting selection.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('idempotency_payload_mismatch', $e->getMessage());
        }

        $cutId = $opened['initial_cut']['cut_id'];
        try {
            $service->page('government', $opened['session_id'], $cutId, 'roster', null, null, 129);
            self::fail('Expected page_limit_exceeded.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('page_limit_exceeded', $e->getMessage());
        }

        $page1 = $service->page('government', $opened['session_id'], $cutId, 'roster', null, null, 1);
        self::assertCount(1, $page1['rows']);
        self::assertTrue($page1['has_more']);
        self::assertNotNull($page1['next_cursor']);

        try {
            $service->page('government', $opened['session_id'], $cutId, 'coverage', null, $page1['next_cursor'], 1);
            self::fail('Expected cursor_scope_mismatch when reusing roster cursor on coverage stream.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('cursor_scope_mismatch', $e->getMessage());
        }
    }
}
