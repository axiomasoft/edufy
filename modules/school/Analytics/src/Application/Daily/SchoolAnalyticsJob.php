<?php

declare(strict_types=1);

namespace Analytics\Application\Daily;

use Analytics\Application\Ports\Platform\LifecycleSchoolDirectory;
use Analytics\Application\Ports\Platform\SettingsPort;
use Analytics\Application\Sources\AiCoreSource;
use Analytics\Application\Sources\BillingSource;
use Analytics\Application\Sources\JournalSource;
use Analytics\Application\Sources\ModerationSource;
use Analytics\Application\Sources\ShowcaseSource;
use Analytics\Contracts\GovernmentSchoolFactsFeed;
use Analytics\Contracts\SchoolFactsPublication;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use DateTimeImmutable;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final readonly class SchoolAnalyticsJob
{
    public function __construct(
        private LifecycleSchoolDirectory $schools,
        private TenantContext $tenant,
        private JournalSource $journal,
        private ModerationSource $moderation,
        private BillingSource $billing,
        private ShowcaseSource $showcase,
        private AiCoreSource $aiCore,
        private SettingsPort $settings,
        private GovernmentSchoolFactsFeed $facts,
        private SchoolFactsPublication $publisher,
    ) {}

    public function run(DateTimeImmutable $runAt, ?IncrementalWindow $window = null): int
    {
        $window ??= IncrementalWindow::nightly(runAt: $runAt);

        return $this->tenant->runFor(TenantKey::platform(), function () use ($runAt, $window): int {
            $started = microtime(as_float: true);
            $rows = 0;
            $maxAgeMinutes = 120;
            try {
                $configured = ModelSnapshot::intFromScalar(
                    $this->settings->resolve(key: 'analytics.school_daily_max_window_minutes', scopeIds: []),
                );
                if ($configured > 0) {
                    $maxAgeMinutes = $configured;
                }
            } catch (\Throwable) {
            }

            $minCell = max(1, min(100, ModelSnapshot::intFromScalar(
                $this->settings->resolve(key: 'gov.aggregate_suppression_k', scopeIds: []),
            )));
            foreach ($this->schools->schoolIds() as $schoolId) {
                foreach ($window->dates(runAt: $runAt) as $date) {
                    $written = $this->tenant->runFor(new TenantKey('school', $schoolId), fn (): int => $this->writeSchoolDate(schoolId: $schoolId, date: $date, minCell: $minCell) ? 1 : 0);
                    $rows += $written;
                }
            }

            $durationMs = (int) round((microtime(as_float: true) - $started) * 1000);
            Log::info('analytics.school_daily.completed', [
                'duration_ms' => $durationMs,
                'row_count' => $rows,
                'last_recalc_at' => $runAt->format(DATE_ATOM),
                'backfill' => $window->backfill,
            ]);

            if ($durationMs > $maxAgeMinutes * 60 * 1000) {
                Log::warning('analytics.school_daily.window_exceeded', [
                    'duration_ms' => $durationMs,
                    'max_window_minutes' => $maxAgeMinutes,
                ]);
            }

            return $rows;
        });
    }

    private function writeSchoolDate(string $schoolId, DateTimeImmutable $date, int $minCell): bool
    {
        $day = $date->format('Y-m-d');
        $journal = $this->journal->dailyMetrics(schoolId: $schoolId, date: $date);
        $payload = [
            'attendance_rate' => $journal->attendanceRate,
            'avg_mark' => $journal->avgMark,
            'at_risk_students_count' => $this->aiCore->atRiskStudentCount(schoolId: $schoolId, date: $date),
            'open_moderation_reports_count' => $this->moderation->openReportCount(schoolId: $schoolId),
            'ai_credits_burn_rate_pct' => $this->billing->burnRatePercent(schoolId: $schoolId, date: $date),
            'enrollment_requests_pending_count' => $this->showcase->pendingEnrollmentCount(schoolId: $schoolId),
            'updated_at' => now('UTC'),
        ];

        // Source adapters above may call remote owners. Only the local write and publication hold a transaction.
        return DB::transaction(function () use ($schoolId, $day, $payload, $minCell): bool {
            $existing = SchoolAnalyticsDaily::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->whereDate(column: 'date', operator: '=', value: $day)
                ->first();

            if ($existing !== null && $this->samePayload(existing: $existing, payload: $payload)) {
                return false;
            }

            SchoolAnalyticsDaily::query()->updateOrCreate(
                attributes: ['school_id' => $schoolId, 'date' => $day],
                values: $payload,
            );
            $this->publisher->publish($this->facts->daily($schoolId, $day, $minCell));

            return true;
        });
    }

    /** @param array<string, mixed> $payload */
    private function samePayload(SchoolAnalyticsDaily $existing, array $payload): bool
    {
        return (string) $existing->attendance_rate === ModelSnapshot::stringValue($payload['attendance_rate'] ?? '')
            && (string) $existing->avg_mark === ModelSnapshot::stringValue($payload['avg_mark'] ?? '')
            && $existing->at_risk_students_count === ModelSnapshot::intFromScalar($payload['at_risk_students_count'] ?? 0)
            && $existing->open_moderation_reports_count === ModelSnapshot::intFromScalar($payload['open_moderation_reports_count'] ?? 0)
            && (string) $existing->ai_credits_burn_rate_pct === ModelSnapshot::stringValue($payload['ai_credits_burn_rate_pct'] ?? '')
            && $existing->enrollment_requests_pending_count === ModelSnapshot::intFromScalar($payload['enrollment_requests_pending_count'] ?? 0);
    }
}
