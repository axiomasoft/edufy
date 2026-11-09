<?php

declare(strict_types=1);

// Only computed arrays are returned, so Laravel config:cache remains supported.
$shape = function (mixed $value) use (&$shape): array {
    if (is_array($value)) {
        if (array_is_list($value)) {
            return ['type' => 'array', 'items' => $value === [] ? new stdClass : $shape($value[0])];
        }

        return ['type' => 'object', 'properties' => array_map($shape, $value), 'required' => array_keys($value), 'additionalProperties' => false];
    }

    return match (true) {
        is_bool($value) => ['type' => 'boolean'],
        is_int($value) => ['type' => 'integer'],
        default => ['type' => 'string'],
    };
};

$definitions = [
    ['key' => 'ai.summary_publication', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'draft_review_window', 'scope_levels' => ['school', 'user'], 'constraints' => ['enum' => ['immediate', 'on_request', 'after_teacher_review', 'draft_review_window']]],
    ['key' => 'ai.homework_check_mode', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'auto_on_submit', 'scope_levels' => ['school', 'class', 'class_subject'], 'constraints' => ['enum' => ['auto_on_submit', 'on_teacher_request', 'off']]],
    ['key' => 'ai.recommendation_frequency', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'monthly', 'scope_levels' => ['school', 'user'], 'constraints' => ['enum' => ['weekly', 'monthly', 'on_demand']]],
    ['key' => 'ai.report_dictation_enabled', 'category' => 'ai', 'value_type' => 'bool', 'default_value' => true, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'ai.task_running_timeout_minutes', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 10, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 120]],
    ['key' => 'ai.vetting_prescreen_hold_timeout_minutes', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 60, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 10080]],
    ['key' => 'ai.summary_review_window_hours', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 2, 'scope_levels' => ['school'], 'constraints' => ['min' => 0, 'max' => 24]],
    ['key' => 'ai.crisis_escalation_sla_minutes', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 5, 'scope_levels' => ['school'], 'constraints' => ['max' => 15]],
    ['key' => 'ai.lsn_events_retention_days', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 90, 'scope_levels' => [], 'constraints' => ['min' => 0, 'max' => 365]],
    ['key' => 'ai.confirmation_reservation_ttl_hours', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 24, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 168]],
    ['key' => 'ai.confirmation_escalation_days', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 7, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 30]],
    ['key' => 'ai.agent_autonomy.homework_check', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'confirm', 'scope_levels' => ['platform', 'school'], 'constraints' => ['enum' => ['confirm', 'assist', 'auto'], 'platform_minimum' => 'confirm']],
    ['key' => 'ai.agent_autonomy.lesson_summary', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'auto', 'scope_levels' => ['platform', 'school'], 'constraints' => ['enum' => ['confirm', 'assist', 'auto'], 'platform_minimum' => 'auto']],
    ['key' => 'ai.agent_autonomy.report_dictation', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'confirm', 'scope_levels' => ['platform', 'school'], 'constraints' => ['enum' => ['confirm', 'assist', 'auto'], 'platform_minimum' => 'confirm']],
    ['key' => 'ai.agent_autonomy.recommendations', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'auto', 'scope_levels' => ['platform', 'school'], 'constraints' => ['enum' => ['confirm', 'assist', 'auto'], 'platform_minimum' => 'auto']],
    ['key' => 'ai.agent_autonomy.moderation', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'auto', 'scope_levels' => ['platform', 'school'], 'constraints' => ['enum' => ['confirm', 'assist', 'auto'], 'platform_minimum' => 'auto']],
    ['key' => 'ai.agent_autonomy.crisis', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'auto', 'scope_levels' => ['platform', 'school'], 'constraints' => ['enum' => ['confirm', 'assist', 'auto'], 'platform_minimum' => 'auto']],
    ['key' => 'ai.agent_autonomy.tutor', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'auto', 'scope_levels' => ['platform', 'school'], 'constraints' => ['enum' => ['confirm', 'assist', 'auto'], 'platform_minimum' => 'auto']],
    ['key' => 'ai.agent_autonomy.tutor_realtime_media', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'auto', 'scope_levels' => ['platform', 'school'], 'constraints' => ['enum' => ['confirm', 'assist', 'auto'], 'platform_minimum' => 'auto']],
    ['key' => 'ai.session_idle_timeout_minutes', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 30, 'scope_levels' => ['platform', 'school'], 'constraints' => ['min' => 1, 'max' => 240]],
    ['key' => 'ai.allow_cross_border_interactive', 'category' => 'ai', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'realtime_tutor.require_biometric_consent_for_avatar', 'category' => 'ai', 'value_type' => 'bool', 'default_value' => true, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'realtime_tutor.default_variant', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'library_assist', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['hybrid', 'avatar_stream', 'library_assist', 'audio_only']]],
    ['key' => 'ai.agent_autonomy.school_copilot', 'category' => 'ai', 'value_type' => 'enum', 'default_value' => 'assist', 'scope_levels' => ['platform', 'school'], 'constraints' => ['enum' => ['confirm', 'assist', 'auto'], 'platform_minimum' => 'assist']],
    ['key' => 'ai.ai_task_payloads_retention_days', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 90, 'scope_levels' => [], 'constraints' => ['min' => 0, 'max' => 365]],
    ['key' => 'jrn.behavior_note_parent_visible_default', 'category' => 'journal', 'value_type' => 'bool', 'default_value' => true, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'jrn.parent_sees_marks_delay_hours', 'category' => 'journal', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => ['school'], 'constraints' => ['min' => 0, 'max' => 72]],
    ['key' => 'jrn.grade_rounding_mode', 'category' => 'journal', 'value_type' => 'enum', 'default_value' => 'round_half_up', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['round_half_up', 'round_half_even', 'truncate']]],
    ['key' => 'jrn.term_calculation_weighting', 'category' => 'journal', 'value_type' => 'enum', 'default_value' => 'mark_and_category_weight', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['mark_and_category_weight', 'category_weight_only', 'simple_average']]],
    ['key' => 'jrn.pass_fail_term_rule', 'category' => 'journal', 'value_type' => 'enum', 'default_value' => 'all_pass_required', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['all_pass_required', 'majority_pass']]],
    ['key' => 'jrn.year_calculation_method', 'category' => 'journal', 'value_type' => 'enum', 'default_value' => 'average_of_terms', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['average_of_terms', 'exam_weighted']]],
    ['key' => 'jrn.exam_weight_in_year', 'category' => 'journal', 'value_type' => 'decimal', 'default_value' => '0.2', 'scope_levels' => ['school'], 'constraints' => ['min' => '0', 'max' => '1']],
    ['key' => 'jrn.term_mark_finalization_mode', 'category' => 'journal', 'value_type' => 'enum', 'default_value' => 'teacher_confirm', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['teacher_confirm', 'auto_publish']]],
    ['key' => 'jrn.retake_counting_rule', 'category' => 'journal', 'value_type' => 'enum', 'default_value' => 'latest_attempt', 'scope_levels' => ['school', 'class_subject'], 'constraints' => ['enum' => ['latest_attempt', 'best_attempt', 'average_attempts']]],
    ['key' => 'jrn.excused_absence_requires_proof', 'category' => 'journal', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'jrn.parent_sees_behavior_delay_hours', 'category' => 'journal', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => ['school'], 'constraints' => ['min' => 0, 'max' => 72]],
    ['key' => 'jrn.dispute_hides_mark_pending_review', 'category' => 'journal', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'msg.student_dm_enabled', 'category' => 'messaging', 'value_type' => 'bool', 'default_value' => true, 'scope_levels' => ['school', 'class'], 'constraints' => null],
    ['key' => 'msg.parent_teacher_hours', 'category' => 'messaging', 'value_type' => 'json', 'default_value' => ['from' => '08:00', 'to' => '20:00'], 'scope_levels' => ['school', 'user'], 'constraints' => null],
    ['key' => 'msg.parent_teacher_hours_enforcement', 'category' => 'messaging', 'value_type' => 'enum', 'default_value' => 'advisory', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['advisory', 'blocking']]],
    ['key' => 'msg.parent_to_parent_enabled', 'category' => 'messaging', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school', 'class'], 'constraints' => null],
    ['key' => 'msg.parent_visibility_of_child_dm', 'category' => 'messaging', 'value_type' => 'enum', 'default_value' => 'off', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['off', 'on_request', 'always']]],
    ['key' => 'msg.pending_review_hides_content', 'category' => 'messaging', 'value_type' => 'bool', 'default_value' => true, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'mod.ai_prescreen_thresholds', 'category' => 'moderation', 'value_type' => 'json', 'default_value' => ['toxicity' => ['warn' => '0.30', 'queue_to_human' => '0.60', 'hard_block' => '0.85'], 'hate' => ['warn' => '0.20', 'queue_to_human' => '0.50', 'hard_block' => '0.80'], 'sexual' => ['warn' => '0.15', 'queue_to_human' => '0.35', 'hard_block' => '0.60'], 'self_harm' => ['queue_to_human' => '0.15', 'hard_block' => '0.40', 'crisis' => true], 'grooming' => ['queue_to_human' => '0.10', 'hard_block' => '0.30', 'crisis' => true]], 'scope_levels' => ['school'], 'constraints' => ['override' => 'tighten_only']],
    ['key' => 'soc.student_posting', 'category' => 'social', 'value_type' => 'enum', 'default_value' => 'premoderated', 'scope_levels' => ['school', 'class'], 'constraints' => ['enum' => ['free', 'premoderated', 'off']]],
    ['key' => 'soc.ai_moderation_enabled', 'category' => 'social', 'value_type' => 'bool', 'default_value' => true, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'soc.achievement_publish_role', 'category' => 'social', 'value_type' => 'enum', 'default_value' => 'teacher_of_student', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['teacher_of_student', 'homeroom_only', 'any_staff']]],
    ['key' => 'soc.showcase_promotion_role', 'category' => 'social', 'value_type' => 'enum', 'default_value' => 'admin_only', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['admin_only', 'any_staff']]],
    ['key' => 'soc.student_created_communities_enabled', 'category' => 'social', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'soc.club_default_join_policy', 'category' => 'social', 'value_type' => 'enum', 'default_value' => 'approval', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['auto', 'approval', 'invite']]],
    ['key' => 'soc.graduation_archive_mode', 'category' => 'social', 'value_type' => 'enum', 'default_value' => 'auto_on_year_end', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['auto_on_year_end', 'manual']]],
    ['key' => 'pub.site_enabled', 'category' => 'showcase', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'ntf.digest_mode', 'category' => 'notifications', 'value_type' => 'enum', 'default_value' => 'realtime', 'scope_levels' => ['user'], 'constraints' => ['enum' => ['realtime', 'daily_digest']]],
    ['key' => 'ntf.digest_send_hour', 'category' => 'notifications', 'value_type' => 'int', 'default_value' => 8, 'scope_levels' => ['user'], 'constraints' => ['min' => 0, 'max' => 23]],
    ['key' => 'ntf.digest_window_hours', 'category' => 'notifications', 'value_type' => 'int', 'default_value' => 24, 'scope_levels' => ['user'], 'constraints' => ['min' => 1, 'max' => 168]],
    ['key' => 'ntf.digest_send_jitter_minutes', 'category' => 'notifications', 'value_type' => 'int', 'default_value' => 30, 'scope_levels' => ['user'], 'constraints' => ['min' => 0, 'max' => 59]],
    ['key' => 'ntf.channel_allowlist', 'category' => 'notifications', 'value_type' => 'json', 'default_value' => ['grades' => ['inapp', 'push', 'email'], 'homework' => ['inapp', 'push', 'email'], 'attendance' => ['inapp', 'push', 'email'], 'behavior' => ['inapp', 'push', 'email'], 'messages' => ['inapp', 'push'], 'social' => ['inapp', 'push'], 'billing' => ['inapp', 'email'], 'ai_summaries' => ['inapp', 'email'], 'crisis' => ['inapp', 'push', 'email', 'sms'], 'enrollment' => ['inapp', 'push', 'email'], 'schedule' => ['inapp', 'push', 'email'], 'moderation' => ['inapp', 'email']], 'scope_levels' => [], 'constraints' => null],
    ['key' => 'ntf.crisis_recipient_roles', 'category' => 'notifications', 'value_type' => 'json', 'default_value' => ['legal_representative', 'homeroom_teacher', 'director'], 'scope_levels' => [], 'constraints' => null],
    ['key' => 'ntf.retention_days', 'category' => 'notifications', 'value_type' => 'int', 'default_value' => 365, 'scope_levels' => ['school'], 'constraints' => ['min' => 1]],
    ['key' => 'audit.retention_days', 'category' => 'audit', 'value_type' => 'int', 'default_value' => 1095, 'scope_levels' => [], 'constraints' => ['min' => 1095, 'platform_minimum' => 1095]],
    ['key' => 'marketplace.adult_age_years', 'category' => 'platform', 'value_type' => 'int', 'default_value' => 18, 'scope_levels' => ['platform'], 'constraints' => ['min' => 1, 'max' => 120]],
    ['key' => 'platform.outbox_relay_batch_size', 'category' => 'platform', 'value_type' => 'int', 'default_value' => 100, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 1000]],
    ['key' => 'platform.outbox_max_attempts', 'category' => 'platform', 'value_type' => 'int', 'default_value' => 8, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 20]],
    ['key' => 'platform.outbox_backoff_base_seconds', 'category' => 'platform', 'value_type' => 'int', 'default_value' => 5, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 300]],
    ['key' => 'platform.outbox_delivered_retention_hours', 'category' => 'platform', 'value_type' => 'int', 'default_value' => 72, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 720]],
    ['key' => 'platform.outbox_dead_letter_alert_after_minutes', 'category' => 'platform', 'value_type' => 'int', 'default_value' => 15, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 1440]],
    ['key' => 'platform.inbox_retention_days', 'category' => 'platform', 'value_type' => 'int', 'default_value' => 14, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 90]],
    ['key' => 'att.investigation_hold_days', 'category' => 'attachments', 'value_type' => 'int', 'default_value' => 90, 'scope_levels' => [], 'constraints' => ['min' => 0, 'max' => 365]],
    ['key' => 'privacy.msg_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 1095, 'scope_levels' => [], 'constraints' => ['min' => 180, 'max' => 3650, 'platform_minimum' => 180]],
    ['key' => 'privacy.msg_metadata_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 1095, 'scope_levels' => [], 'constraints' => ['min' => 1095, 'max' => 3650, 'platform_minimum' => 1095]],
    ['key' => 'privacy.soc_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 1095, 'scope_levels' => [], 'constraints' => ['min' => 365, 'max' => 3650, 'platform_minimum' => 365]],
    ['key' => 'privacy.crisis_event_retention_years', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 3, 'scope_levels' => [], 'constraints' => ['min' => 3, 'max' => 10, 'platform_minimum' => 3]],
    ['key' => 'idt.child_account_creation_mode', 'category' => 'identity', 'value_type' => 'enum', 'default_value' => 'hybrid', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['admin_only', 'parent_self_service', 'hybrid']]],
    ['key' => 'idt.enrollment_auto_close_on_archive', 'category' => 'identity', 'value_type' => 'bool', 'default_value' => true, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'idt.staff_termination_unassigns_subjects', 'category' => 'identity', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'sch.absence_short_term_threshold_days', 'category' => 'schedule', 'value_type' => 'int', 'default_value' => 5, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 30]],
    ['key' => 'sch.room_overlap_check_mode', 'category' => 'schedule', 'value_type' => 'enum', 'default_value' => 'warn', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['enforce', 'warn', 'off']]],
    ['key' => 'sch.week_parity_rule', 'category' => 'schedule', 'value_type' => 'enum', 'default_value' => 'iso_calendar_week', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['iso_calendar_week', 'term_relative']]],
    ['key' => 'sch.materialization_horizon_days', 'category' => 'schedule', 'value_type' => 'int', 'default_value' => 14, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 90]],
    ['key' => 'sch.substitute_notice_highlight_hours', 'category' => 'schedule', 'value_type' => 'int', 'default_value' => 48, 'scope_levels' => ['school'], 'constraints' => ['min' => 0, 'max' => 168]],
    ['key' => 'billing.grant_rollover', 'category' => 'billing', 'value_type' => 'enum', 'default_value' => 'none', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['none', 'full']]],
    ['key' => 'billing.purchased_expiry_months', 'category' => 'billing', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => [], 'constraints' => ['min' => 0]],
    ['key' => 'billing.overdraft_buffer_credits', 'category' => 'billing', 'value_type' => 'decimal', 'default_value' => '0', 'scope_levels' => ['school'], 'constraints' => ['min' => '0']],
    ['key' => 'billing.plan_change_grant_mode', 'category' => 'billing', 'value_type' => 'enum', 'default_value' => 'upgrade_immediate_delta', 'scope_levels' => [], 'constraints' => ['enum' => ['upgrade_immediate_delta', 'next_reset_only']]],
    ['key' => 'billing.burn_alert_thresholds', 'category' => 'billing', 'value_type' => 'json', 'default_value' => [75, 90, 100], 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'billing.postpaid_invoicing', 'category' => 'billing', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'billing.overdue_policy', 'category' => 'billing', 'value_type' => 'enum', 'default_value' => 'block_topup', 'scope_levels' => [], 'constraints' => ['enum' => ['block_topup', 'block_new_ai', 'none']]],
    ['key' => 'billing.auto_topup_allowed', 'category' => 'billing', 'value_type' => 'bool', 'default_value' => true, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'billing.ledger_write_max_retries', 'category' => 'billing', 'value_type' => 'int', 'default_value' => 5, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 10]],
    ['key' => 'billing.reservation_ttl_minutes', 'category' => 'billing', 'value_type' => 'int', 'default_value' => 60, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 1440]],
    ['key' => 'billing.checkpoint_cadence_hours', 'category' => 'billing', 'value_type' => 'int', 'default_value' => 24, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 168]],
    ['key' => 'mod.held_queue_sla_hours', 'category' => 'moderation', 'value_type' => 'int', 'default_value' => 24, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 168]],
    ['key' => 'mod.teacher_appeal_window_days', 'category' => 'moderation', 'value_type' => 'int', 'default_value' => 30, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 365]],
    ['key' => 'soc.consent_revocation_review_sla_hours', 'category' => 'social', 'value_type' => 'int', 'default_value' => 72, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 720]],
    ['key' => 'mod.pending_snapshot_ttl_hours', 'category' => 'moderation', 'value_type' => 'int', 'default_value' => 72, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 720]],
    ['key' => 'privacy.ai_profile_revocation_review_sla_hours', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 72, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 720]],
    ['key' => 'gov.appointment_max_months', 'category' => 'gov', 'value_type' => 'int', 'default_value' => 12, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 60]],
    ['key' => 'gov.contingent_wave_rollout_date', 'category' => 'gov', 'value_type' => 'string', 'default_value' => '2026-09-19', 'scope_levels' => [], 'constraints' => null],
    ['key' => 'gov.contingent_submission_deadline_mmdd', 'category' => 'gov', 'value_type' => 'string', 'default_value' => '10-15', 'scope_levels' => ['region', 'country'], 'constraints' => null],
    ['key' => 'gov.contingent_export_format', 'category' => 'gov', 'value_type' => 'enum', 'default_value' => 'json', 'scope_levels' => ['region', 'country'], 'constraints' => ['enum' => ['json', 'csv']]],
    ['key' => 'gov.ministry_staff_retention_days', 'category' => 'gov', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => [], 'constraints' => ['min' => 0, 'max' => 36500, 'platform_minimum' => 0]],
    ['key' => 'clubs.student_self_enroll', 'category' => 'clubs', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'clubs.enrollment_parent_approval', 'category' => 'clubs', 'value_type' => 'bool', 'default_value' => true, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'clubs.soc_facade_auto_create', 'category' => 'clubs', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'clubs.follow_school_calendar', 'category' => 'clubs', 'value_type' => 'bool', 'default_value' => true, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'clubs.lesson_overlap_check_mode', 'category' => 'clubs', 'value_type' => 'enum', 'default_value' => 'warn', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['enforce', 'warn', 'off']]],
    ['key' => 'ai.knowledge_map_retention_days', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 1095, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 3650]],
    ['key' => 'ai.derived_artifacts_retention_days', 'category' => 'ai', 'value_type' => 'int', 'default_value' => 1095, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 3650]],
    ['key' => 'kb.pretraining_gate_enabled', 'category' => 'ai', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'content.template_rotation_window', 'category' => 'content', 'value_type' => 'int', 'default_value' => 5, 'scope_levels' => ['school'], 'constraints' => ['min' => 1]],
    ['key' => 'content.max_job_attempts', 'category' => 'content', 'value_type' => 'int', 'default_value' => 3, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 10]],
    ['key' => 'content.default_video_provider', 'category' => 'content', 'value_type' => 'string', 'default_value' => '', 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'content.default_tts_provider', 'category' => 'content', 'value_type' => 'string', 'default_value' => '', 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'content.allow_cross_border_generation', 'category' => 'content', 'value_type' => 'bool', 'default_value' => false, 'scope_levels' => ['school'], 'constraints' => null],
    ['key' => 'content.production_priority_scope', 'category' => 'content', 'value_type' => 'enum', 'default_value' => 'platform_first', 'scope_levels' => ['school'], 'constraints' => ['enum' => ['platform_first', 'fifo']]],
    ['key' => 'content.rejected_assets_retention_days', 'category' => 'content', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => [], 'constraints' => ['min' => 0, 'max' => 1825, 'platform_minimum' => 0]],
    ['key' => 'privacy.kb_pretraining_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => [], 'constraints' => ['min' => 0, 'max' => 3650, 'platform_minimum' => 0]],
    ['key' => 'privacy.ai_session_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => [], 'constraints' => ['min' => 0, 'max' => 3650, 'platform_minimum' => 0]],
    ['key' => 'privacy.ai_vlm_result_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => [], 'constraints' => ['min' => 0, 'max' => 3650, 'platform_minimum' => 0]],
    ['key' => 'privacy.ai_task_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 90, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 365]],
    ['key' => 'privacy.ai_prescreen_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 180, 'scope_levels' => [], 'constraints' => ['min' => 1, 'max' => 730]],
];
$definitions[] = ['key' => 'gov.aggregate_suppression_k', 'category' => 'gov', 'value_type' => 'int', 'default_value' => 5, 'scope_levels' => [], 'constraints' => ['min' => 5, 'platform_minimum' => 5], 'minimum_key' => 'gov.aggregate_suppression_k_floor',
    'value_schema' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', 'type' => 'integer', 'minimum' => 5]];
$definitions[] = ['key' => 'gov.aggregate_suppression_k_floor', 'category' => 'gov', 'value_type' => 'int', 'default_value' => 5, 'scope_levels' => [], 'constraints' => ['min' => 5], 'resolution' => 'maximum',
    'value_schema' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', 'type' => 'integer', 'minimum' => 5]];
$definitions[] = ['key' => 'privacy.att_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 730, 'scope_levels' => ['school', 'region', 'country'], 'constraints' => ['min' => 365, 'platform_minimum' => 365], 'minimum_key' => 'privacy.att_retention_floor_days',
    'value_schema' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', 'type' => 'integer', 'minimum' => 365]];
$definitions[] = ['key' => 'privacy.att_retention_floor_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => ['region', 'country'], 'constraints' => ['min' => 0], 'resolution' => 'maximum',
    'value_schema' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', 'type' => 'integer', 'minimum' => 0]];
$definitions[] = ['key' => 'privacy.mkt_author_profile_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => [], 'constraints' => ['min' => 0, 'max' => 36500, 'platform_minimum' => 0]];
$definitions[] = ['key' => 'privacy.mkt_live_recording_retention_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 365, 'scope_levels' => [], 'constraints' => ['min' => 90, 'max' => 1825, 'platform_minimum' => 90], 'minimum_key' => 'privacy.mkt_live_recording_floor_days',
    'value_schema' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', 'type' => 'integer', 'minimum' => 90]];
$definitions[] = ['key' => 'privacy.mkt_live_recording_floor_days', 'category' => 'privacy', 'value_type' => 'int', 'default_value' => 0, 'scope_levels' => ['region', 'country'], 'constraints' => ['min' => 0], 'resolution' => 'maximum',
    'value_schema' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', 'type' => 'integer', 'minimum' => 0]];

foreach ($definitions as &$definition) {
    $definition += ['schema_version' => 1, 'resolution' => 'replace', 'minimum_key' => null];
    $schema = $shape($definition['default_value']);
    if ($definition['value_type'] === 'enum') {
        $schema['enum'] = $definition['constraints']['enum'] ?? [];
    }
    if ($definition['value_type'] === 'decimal') {
        $schema['pattern'] = '^-?[0-9]+(?:\.[0-9]+)?$';
    }
    if ($definition['key'] === 'msg.parent_teacher_hours') {
        /** @var array<string, array<string, mixed>> $properties */
        $properties = $schema['properties'] ?? [];
        foreach (['from', 'to'] as $field) {
            $properties[$field]['pattern'] = '^(?:[01][0-9]|2[0-3]):[0-5][0-9]$';
        }
        $schema['properties'] = $properties;
    }
    if ($definition['key'] === 'ntf.channel_allowlist') {
        /** @var array<string, array{items: array<string, mixed>, uniqueItems?: bool}> $properties */
        $properties = $schema['properties'] ?? [];
        foreach ($properties as &$category) {
            $category['items']['enum'] = ['inapp', 'push', 'email', 'sms'];
            $category['uniqueItems'] = true;
        }
        unset($category);
        $schema['properties'] = $properties;
    }
    if ($definition['key'] === 'billing.burn_alert_thresholds') {
        $items = $schema['items'] ?? [];
        $schema['items'] = (is_array($items) ? $items : []) + ['minimum' => 0, 'maximum' => 100];
        $schema['uniqueItems'] = true;
    }
    $definition['value_schema'] ??= ['$schema' => 'https://json-schema.org/draft/2020-12/schema'] + $schema;
}
unset($definition);

return ['definitions' => $definitions];
