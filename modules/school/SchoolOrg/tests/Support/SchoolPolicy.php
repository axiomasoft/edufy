<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use SchoolOrg\Domain\Models\School;

/**
 * C1.1: Platform owns the settings (B4.1); the school reads the required policy snapshot of its scope from the local
 * carrier_policy_snapshot (Edufy\Outbox\ReadsPolicySnapshot). School module tests seed that snapshot with the platform
 * catalog defaults of the school keys (modules/platform/Platform/config/settings.php) instead of the platform seeders
 * (SetScopeLevelsSeeder/SetDefinitionsSeeder); a test override still goes through SettingsPort::put.
 */
final class SchoolPolicy
{
    /** Tests travel in time; the seeded snapshot stays fresh for the whole run (real clock vs travelled now). */
    private const FRESH_SECONDS = 10 * 366 * 86_400;

    /** @var array<string, mixed> */
    public const DEFAULTS = [
        'sch.room_overlap_check_mode' => 'warn',
        'sch.week_parity_rule' => 'iso_calendar_week',
        'sch.materialization_horizon_days' => 14,
        'sch.absence_short_term_threshold_days' => 5,
        'jrn.behavior_note_parent_visible_default' => true,
        'jrn.dispute_hides_mark_pending_review' => false,
        'jrn.exam_weight_in_year' => '0.2',
        'jrn.excused_absence_requires_proof' => false,
        'jrn.grade_rounding_mode' => 'round_half_up',
        'jrn.parent_sees_behavior_delay_hours' => 0,
        'jrn.parent_sees_marks_delay_hours' => 0,
        'jrn.pass_fail_term_rule' => 'all_pass_required',
        'jrn.retake_counting_rule' => 'latest_attempt',
        'jrn.term_calculation_weighting' => 'mark_and_category_weight',
        'jrn.term_mark_finalization_mode' => 'teacher_confirm',
        'jrn.year_calculation_method' => 'average_of_terms',
        'ai.homework_check_mode' => 'auto_on_submit',
        'ai.vetting_prescreen_hold_timeout_minutes' => 60,
    ];

    /** @param array<string, mixed> $values */
    public static function forSchool(string $schoolId, array $values = []): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), fn () => app(PolicySnapshot::class)->remember('school', $schoolId, 1, $values + self::DEFAULTS, [], self::FRESH_SECONDS));
    }

    /**
     * Every school created by the test gets the snapshot (the former seeders ran before the schools existed).
     *
     * @param  array<string, mixed>  $values
     */
    public static function forEverySchool(array $values = []): void
    {
        self::forPlatform($values);
        School::created(static fn (School $school) => self::forSchool((string) $school->getKey(), $values));
    }

    /** @param array<string, mixed> $values */
    public static function forPlatform(array $values = []): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(PolicySnapshot::class)->remember('platform', null, 1, $values + self::DEFAULTS, [], self::FRESH_SECONDS));
    }
}
