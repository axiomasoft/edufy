<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use Edufy\Testing\PolicySnapshotFixture;

/**
 * Platform-owned settings read by AiCore, with the platform catalog defaults (modules/platform/Platform/config/settings.php,
 * keys referenced in modules/ai/AiCore). Seeds the local policy snapshot instead of the platform seeders.
 */
final class AiPolicy
{
    /** @var array<string, mixed> */
    public const DEFAULTS = [
        'ai.agent_autonomy.homework_check' => 'confirm',
        'ai.agent_autonomy.lesson_summary' => 'auto',
        'ai.agent_autonomy.report_dictation' => 'confirm',
        'ai.agent_autonomy.recommendations' => 'auto',
        'ai.agent_autonomy.moderation' => 'auto',
        'ai.agent_autonomy.crisis' => 'auto',
        'ai.agent_autonomy.tutor' => 'auto',
        'ai.agent_autonomy.tutor_realtime_media' => 'auto',
        'ai.agent_autonomy.school_copilot' => 'assist',
        'ai.allow_cross_border_interactive' => false,
        'ai.crisis_escalation_sla_minutes' => 5,
        'ai.derived_artifacts_retention_days' => 1095,
        'ai.homework_check_mode' => 'auto_on_submit',
        'ai.knowledge_map_retention_days' => 1095,
        'ai.session_idle_timeout_minutes' => 30,
        'ai.summary_publication' => 'draft_review_window',
        'ai.task_running_timeout_minutes' => 10,
        'ntf.channel_allowlist' => [
            'grades' => [
                0 => 'inapp',
                1 => 'push',
                2 => 'email',
            ],
            'homework' => [
                0 => 'inapp',
                1 => 'push',
                2 => 'email',
            ],
            'attendance' => [
                0 => 'inapp',
                1 => 'push',
                2 => 'email',
            ],
            'behavior' => [
                0 => 'inapp',
                1 => 'push',
                2 => 'email',
            ],
            'messages' => [
                0 => 'inapp',
                1 => 'push',
            ],
            'social' => [
                0 => 'inapp',
                1 => 'push',
            ],
            'billing' => [
                0 => 'inapp',
                1 => 'email',
            ],
            'ai_summaries' => [
                0 => 'inapp',
                1 => 'email',
            ],
            'crisis' => [
                0 => 'inapp',
                1 => 'push',
                2 => 'email',
                3 => 'sms',
            ],
            'enrollment' => [
                0 => 'inapp',
                1 => 'push',
                2 => 'email',
            ],
            'schedule' => [
                0 => 'inapp',
                1 => 'push',
                2 => 'email',
            ],
            'moderation' => [
                0 => 'inapp',
                1 => 'email',
            ],
        ],
        'ntf.crisis_recipient_roles' => [
            0 => 'legal_representative',
            1 => 'homeroom_teacher',
            2 => 'director',
        ],
        'ntf.digest_mode' => 'realtime',
        'privacy.ai_prescreen_retention_days' => 180,
        'privacy.ai_profile_revocation_review_sla_hours' => 72,
        'privacy.ai_session_retention_days' => 0,
        'privacy.ai_task_retention_days' => 90,
        'privacy.ai_vlm_result_retention_days' => 0,
        'privacy.crisis_event_retention_years' => 3,
        'realtime_tutor.default_variant' => 'library_assist',
        'realtime_tutor.require_biometric_consent_for_avatar' => true,
    ];

    /** @param array<string, mixed> $overrides */
    public static function forPlatform(array $overrides = []): void
    {
        PolicySnapshotFixture::platform(array_replace(self::DEFAULTS, $overrides));
    }

    /** @param array<string, mixed> $overrides */
    public static function forSchool(string $schoolId, array $overrides = []): void
    {
        PolicySnapshotFixture::school($schoolId, array_replace(self::DEFAULTS, $overrides));
    }
}
