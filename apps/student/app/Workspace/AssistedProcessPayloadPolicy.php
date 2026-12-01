<?php

declare(strict_types=1);

namespace App\Workspace;

use stdClass;

final readonly class AssistedProcessPayloadPolicy
{
    public const int MAX_DEPTH = 4;

    public const int MAX_NODES = 64;

    public const int MAX_STRING_BYTES = 1000;

    public const array FORBIDDEN_KEYS = [
        'actor_id', 'parent_id', 'teacher_id', 'role', 'roles',
        'permissions', 'grants', 'acting_as', 'actor_credential',
        'service_credential', 'policy_approved', 'official_mark_id',
        'official_mark_value', 'infer_official_grade', 'internal_teacher_note',
        'peer_comparison_ranking', 'other_students_grades', 'private_text',
        'sql', 'debug', 'trace',
    ];

    private const array ACTION_PAYLOAD_SCHEMAS = [
        'parent_meeting_agenda' => [
            'audiences' => ['school_staff'],
            'fields' => ['publish_agenda' => 'bool', 'note' => 'nullable_string', 'agenda_items' => 'string_list'],
        ],
        'parent_progress_explanation' => [
            'audiences' => ['parent'],
            'fields' => ['acknowledged' => 'bool', 'follow_up_question' => 'nullable_string'],
        ],
        'student_study_plan_review' => [
            'audiences' => ['student', 'parent', 'school_staff'],
            'fields' => ['acknowledged' => 'bool', 'confirmed_steps' => 'string_list'],
        ],
    ];

    private const array SCHOOL_EVENT_KINDS = ['parent_meeting', 'assembly', 'excursion', 'olympiad', 'open_day', 'other'];

    private const array CONFIRM_RSVP_PAYLOAD = ['participant_rsvp' => 'confirmed'];

    private const array OUTPUT_TOP_LEVEL_ALLOWLIST = [
        'ready' => [
            'state', 'process_id', 'process_kind', 'audience', 'student_id',
            'fact_revision', 'confirmable', 'hold_active', 'data_minimized',
            'explanation_text', 'proposal', 'witness',
        ],
        'action_confirmed' => [
            'state', 'process_id', 'operation_id', 'action_id', 'process_kind',
            'audience', 'fact_revision', 'owner_effect_ref',
            'official_grade_inferred', 'replayed', 'witness',
        ],
        'nonconfirmable_preview' => ['state', 'reason', 'process_id', 'hold_active', 'confirmable'],
        'stale_fact_revision' => ['state', 'reason', 'process_id', 'fact_revision'],
        'conflict' => ['state', 'reason', 'operation_id'],
        'denied' => ['state', 'reason'],
        'consent_revoked' => ['state', 'reason'],
        'expired' => ['state', 'reason'],
        'not_found' => ['state', 'reason'],
        'invalid_input' => ['state', 'reason'],
        'unavailable' => ['state', 'reason'],
    ];

    private const array PROPOSAL_FACTS_ALLOWLIST = [
        'parent_meeting_agenda' => ['class_label', 'agenda_draft', 'meeting_date'],
        'parent_progress_explanation' => ['attendance_summary', 'progress_summary', 'subject_label'],
        'student_study_plan_review' => ['topic_label', 'plan_summary'],
    ];

    /**
     * @return array{ok: true, payload: array}|array{ok: false, state: string, status: int, reason: string}
     */
    public function validateActionPayload(string $processKind, string $audience, array $actionPayload): array
    {
        if (($failure = $this->validateTree($actionPayload)) !== null) {
            return $failure;
        }

        if (in_array($processKind, self::SCHOOL_EVENT_KINDS, true)) {
            return in_array($audience, ['student', 'parent', 'school_staff'], true)
                && $actionPayload === self::CONFIRM_RSVP_PAYLOAD
                ? ['ok' => true, 'payload' => $actionPayload]
                : $this->reject('disallowed_action_payload_field');
        }

        $schema = self::ACTION_PAYLOAD_SCHEMAS[$processKind] ?? null;
        if ($schema === null || ! in_array($audience, $schema['audiences'], true)) {
            return $this->reject('unsupported_process_kind');
        }

        $fields = $schema['fields'];
        if (array_diff_key($actionPayload, $fields) !== []) {
            return $this->reject('disallowed_action_payload_field');
        }

        $sanitizedPayload = [];
        foreach ($fields as $key => $type) {
            if (! array_key_exists($key, $actionPayload)) {
                continue;
            }
            $value = $actionPayload[$key];
            $valid = match ($type) {
                'bool' => is_bool($value),
                'nullable_string' => $value === null || (is_string($value) && strlen($value) <= 500),
                'string_list' => $this->isStringList($value),
            };
            if (! $valid) {
                return $this->reject('disallowed_action_payload_field');
            }
            $sanitizedPayload[$key] = $value;
        }

        return ['ok' => true, 'payload' => $sanitizedPayload];
    }

    /**
     * @return array{ok: false, state: string, status: int, reason: string}|null
     */
    public function validateTree(array $payload): ?array
    {
        $nodes = 0;

        return $this->inspectNode($payload, 0, $nodes);
    }

    private function inspectNode(mixed $value, int $depth, int &$nodes): ?array
    {
        if (++$nodes > self::MAX_NODES || $depth > self::MAX_DEPTH) {
            return $this->reject('action_payload_complexity_exceeded');
        }
        if (is_string($value) && (strlen($value) > self::MAX_STRING_BYTES
            || str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8'))) {
            return $this->reject('invalid_action_payload_string');
        }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value as $key => $child) {
                if (in_array($key, self::FORBIDDEN_KEYS, true)) {
                    return $this->reject('forged_authority_or_grade_inference_rejected', 'denied');
                }
                if (($failure = $this->inspectNode($child, $depth + 1, $nodes)) !== null) {
                    return $failure;
                }
            }
        }

        return null;
    }

    private function isStringList(mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 20) {
            return false;
        }
        foreach ($value as $item) {
            if (! is_string($item) || strlen($item) > 200) {
                return false;
            }
        }

        return true;
    }

    private function reject(string $reason, string $state = 'invalid_input'): array
    {
        return ['ok' => false, 'state' => $state, 'status' => 422, 'reason' => $reason];
    }

    public function projectResponseBody(array $body, ?string $processKind = null): array
    {
        $state = $body['state'] ?? null;
        if (! is_string($state) || ! isset(self::OUTPUT_TOP_LEVEL_ALLOWLIST[$state])) {
            return ['state' => 'unavailable'];
        }

        $effectiveKind = is_string($body['process_kind'] ?? null) ? $body['process_kind'] : $processKind;
        $projected = ['state' => $state];
        foreach (self::OUTPUT_TOP_LEVEL_ALLOWLIST[$state] as $key) {
            if ($key === 'state' || ! array_key_exists($key, $body)) {
                continue;
            }
            $value = $body[$key];
            if ($key === 'proposal') {
                $projected[$key] = is_array($value) ? $this->projectProposal($value, $effectiveKind) : null;

                continue;
            }
            if ($key === 'witness' && ! app()->environment('testing')) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $projected[$key] = $value;
            }
        }

        return $projected;
    }

    private function projectProposal(array $proposal, ?string $processKind): array
    {
        $projected = [];
        foreach (['suggested_action', 'action_id', 'proposal_digest'] as $key) {
            if (is_string($proposal[$key] ?? null)) {
                $projected[$key] = $proposal[$key];
            }
        }
        if (in_array($processKind, self::SCHOOL_EVENT_KINDS, true)
            && ($proposal['action_payload']['participant_rsvp'] ?? null) === 'confirmed') {
            $projected['action_payload'] = self::CONFIRM_RSVP_PAYLOAD;
        }
        if (is_array($proposal['facts'] ?? null)) {
            $facts = $proposal['facts'];
            $projected['facts'] = [];
            foreach (self::PROPOSAL_FACTS_ALLOWLIST[$processKind ?? ''] ?? [] as $key) {
                if (! in_array($key, self::FORBIDDEN_KEYS, true) && array_key_exists($key, $facts)
                    && (is_scalar($facts[$key]) || $facts[$key] === null)) {
                    $projected['facts'][$key] = $facts[$key];
                }
            }
        }

        return $projected;
    }
}
