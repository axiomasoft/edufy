<?php

declare(strict_types=1);

namespace Moderation\Application\Processes;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\School\SchoolPermissionReader;
use Moderation\Application\Ports\School\SchoolStaffDirectory;
use Moderation\Contracts\SchoolSanctionAdmissionPort;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;

/** Invocation-local owner observations, never a payload proof or a reusable grant. */
final class SchoolSanctionAdmission implements SchoolSanctionAdmissionPort
{
    private const REPORT_FIELDS = ['id', 'school_id', 'reportable_type', 'reportable_id', 'status', 'resolution', 'resolved_by', 'updated_at'];

    private const SANCTION_FIELDS = ['id', 'school_id', 'user_id', 'kind', 'issued_by', 'report_id', 'status', 'revision', 'updated_at'];

    private ?array $current = null;

    public function __construct(private readonly TenantContext $tenant) {}

    /** The process entrypoints own the callback; no observation is accepted from their callers. */
    public function execute(string $edge, string $type, ?string $id, array $payload, ?string $actor, callable $operation): string
    {
        if (DB::transactionLevel() !== 0 || $this->current !== null) {
            $this->unavailable('unexpected_transaction_or_nested_admission');
        }
        $edges = $type === 'mod_complaint'
            ? ['sanctions.report', 'sanctions.take_in_review', 'sanctions.dismiss', 'sanctions.resolve_no_sanction', 'sanctions.resolve_with_sanction']
            : ['sanctions.issue', 'sanctions.expire', 'sanctions.revoke'];
        if (! in_array($edge, $edges, true)) {
            $this->unavailable('unsupported_operation');
        }
        $tenant = $this->tenant->key();
        if (! in_array($tenant->type, ['school', 'platform'], true)) {
            $this->unavailable('school_or_platform_scope_required');
        }
        $school = $tenant->storedId();
        if (in_array($edge, ['sanctions.report', 'sanctions.issue'], true) && ! array_key_exists('school_id', $payload)) {
            $this->unavailable('school_binding_required');
        }
        if (array_key_exists('school_id', $payload) && $payload['school_id'] !== $school) {
            $this->unavailable('school_binding_changed');
        }
        if (isset($payload['_actor_id']) && $payload['_actor_id'] !== $actor
            || isset($payload['issued_by']) && $payload['issued_by'] !== $actor) {
            $this->unavailable('actor_binding_changed');
        }
        $row = null;
        if ($id !== null) {
            $row = $this->row($type, $id, false);
        } elseif ($edge === 'sanctions.issue') {
            $report = $payload['report_id'] ?? null;
            if (! is_string($report)) {
                $this->unavailable('report_binding_required');
            }
            $row = $this->row('mod_complaint', $report, false);
        }
        if ($row !== null && ($row['school_id'] ?? null) !== $school) {
            $this->unavailable('school_binding_changed');
        }
        $target = $type === 'mod_sanction' && $id !== null ? $row['user_id']
            : ($row['reportable_id'] ?? $payload['reportable_id'] ?? null);
        if ($edge === 'sanctions.issue' && (($row['reportable_type'] ?? null) !== 'users'
            || ! is_string($target) || $target === '' || ($payload['user_id'] ?? null) !== $target)
            || isset($payload['user_id']) && $payload['user_id'] !== $target) {
            $this->unavailable('target_binding_changed');
        }
        $facts = ['school' => false, 'platform' => false, 'staff' => false];
        if ($edge === 'sanctions.report') {
            if ($actor === null || $actor === 'system' || $tenant->type !== 'school' || ! is_string($target) || ($payload['reportable_type'] ?? null) !== 'users') {
                $this->unavailable('school_staff_target_required');
            }
            $facts['staff'] = app(SchoolStaffDirectory::class)->isStaff($target);
        } elseif ($edge !== 'sanctions.expire') {
            if ($actor === null || $actor === 'system') {
                $this->unavailable('reviewer_required');
            }
            $kind = $payload['kind'] ?? $row['kind'] ?? 'warning';
            $platformOnly = $kind === 'platform_ban' || $tenant->type !== 'school';
            if (! $platformOnly) {
                $facts['school'] = app(SchoolPermissionReader::class)->roleFor($actor, 'app.contingent.vetting.review') !== null;
            }
            // School cannot issue a platform ban; school-level issue has no Platform fallback.
            if ($platformOnly || ! $facts['school'] && $edge !== 'sanctions.issue') {
                $facts['platform'] = app(PlatformModerationReader::class)->canReviewClubVetting($actor);
            }
        }
        if (DB::transactionLevel() !== 0 || $this->tenant->key() != $tenant) {
            $this->unavailable('observation_context_changed');
        }
        $this->current = compact('edge', 'type', 'id', 'payload', 'actor', 'row', 'target', 'tenant', 'facts') + ['validated' => false, 'delegated' => false];
        try {
            return $operation();
        } finally {
            $this->current = null;
        }
    }

    public function reportTarget(array $payload): ?bool
    {
        if ($this->current === null) {
            return null;
        }
        $this->validate('sanctions.report', $this->current['actor'], [], $payload);

        return $this->current['facts']['staff'];
    }

    public function reporter(?string $actor, array $payload): void
    {
        if ($this->current !== null) {
            $this->validate('sanctions.report', $actor, [], $payload);
        }
    }

    public function expiry(?string $actor, array $subject, array $payload): void
    {
        if ($this->current !== null) {
            $this->validate('sanctions.expire', $actor, $subject, $payload);
        }
    }

    public function reviewer(string $authority, string $edge, ?string $actor, array $subject, array $payload): ?bool
    {
        if ($this->current === null) {
            return null;
        }
        $this->validate($edge, $actor, $subject, $payload);
        $allowed = $this->current['facts'][$authority];
        $this->current['validated'] = $this->current['validated'] || $allowed;

        return $allowed;
    }

    /** Only the already-authorized complaint action may delegate its planned issue under the report lock. */
    public function issueFromComplaint(array $payload, ?string $actor, callable $operation): string
    {
        $parent = $this->current;
        if ($parent === null) {
            // Existing standalone FSM fixtures still use their explicit local authority ports.
            return $operation();
        }
        if (DB::transactionLevel() < 1 || ! $parent['validated'] || $parent['delegated'] || $parent['edge'] !== 'sanctions.resolve_with_sanction'
            || $actor !== $parent['actor'] || $this->tenant->key() != $parent['tenant']
            || ($payload['school_id'] ?? null) !== $parent['tenant']->storedId()
            || ($payload['report_id'] ?? null) !== $parent['id'] || ($payload['user_id'] ?? null) !== $parent['target']
            || ($payload['kind'] ?? null) !== ($parent['payload']['kind'] ?? 'warning')
            || ($payload['ends_at'] ?? null) !== ($parent['payload']['ends_at'] ?? null)
            || ($payload['reason'] ?? null) !== (is_string($parent['payload']['reason'] ?? null) ? $parent['payload']['reason'] : 'Sanction issued from complaint resolution.')
            || ($payload['issued_by'] ?? null) !== $actor) {
            $this->unavailable('nested_issue_binding_changed');
        }
        $row = $this->row('mod_complaint', $parent['id'], true);
        foreach (['id', 'school_id', 'reportable_type', 'reportable_id', 'status'] as $field) {
            if ($row[$field] !== $parent['row'][$field]) {
                $this->unavailable('nested_report_changed');
            }
        }
        if ($row['resolution'] !== 'sanction' || $row['resolved_by'] !== $actor) {
            $this->unavailable('nested_report_not_resolved');
        }
        $parent['delegated'] = true;
        $this->current = [...$parent, 'edge' => 'sanctions.issue', 'type' => 'mod_sanction', 'id' => null,
            'payload' => $payload, 'row' => $row, 'validated' => false];
        try {
            return $operation();
        } finally {
            $this->current = $parent;
        }
    }

    private function validate(string $edge, ?string $actor, array $subject, array $payload): void
    {
        $facts = $this->current;
        if ($facts === null || DB::transactionLevel() < 1 || $this->tenant->key() != $facts['tenant']
            || $edge !== $facts['edge'] || $actor !== $facts['actor'] || $payload !== $facts['payload']
            || $facts['id'] !== null && ($subject['id'] ?? null) !== $facts['id']) {
            $this->unavailable('operation_binding_changed');
        }
        if ($facts['row'] !== null) {
            $type = $facts['id'] === null ? 'mod_complaint' : $facts['type'];
            if ($this->row($type, $facts['row']['id'], true) !== $facts['row']) {
                $this->unavailable('local_subject_changed');
            }
        }
    }

    private function row(string $type, string $id, bool $lock): array
    {
        $class = $type === 'mod_complaint' ? Report::class : Sanction::class;
        $fields = $type === 'mod_complaint' ? self::REPORT_FIELDS : self::SANCTION_FIELDS;
        $query = $class::query()->whereKey($id);

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail($fields)->getAttributes();
    }

    private function unavailable(string $reason): never
    {
        throw new CapabilityUnavailable('moderation.sanctions.admission', 'moderation', $reason);
    }
}
