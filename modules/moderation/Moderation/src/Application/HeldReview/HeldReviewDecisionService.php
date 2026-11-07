<?php

declare(strict_types=1);

namespace Moderation\Application\HeldReview;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Application\Boundary\BoundaryRejected;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Application\Ports\HeldReview\HeldReviewAuthorityPort;
use Moderation\Application\Ports\HeldReview\HeldReviewObjectObserverPort;
use Moderation\Application\Ports\HeldReview\HeldReviewPostApprovalRevokePort;
use Moderation\Application\Ports\Platform\SettingsPort;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Events\ModerationHeldReviewDecided;
use Moderation\Domain\Events\ModerationVerdictRevoked;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\HeldReviewAdmission;
use Moderation\Domain\Models\HeldReviewDecision;
use Moderation\Domain\Models\PrescreenVerdict;
use SensitiveParameter;

final readonly class HeldReviewDecisionService
{
    /** @var array<string, list<string>> */
    private const array OBJECT_TYPES = [
        'community' => ['message', 'post', 'comment', 'attachment', 'submission'],
        'content' => ['kb_entry', 'cnt_module', 'material'],
        'marketplace' => ['listing', 'review'],
        'classroom' => ['homework_submission', 'lesson_note'],
        'government' => ['ministry_staff_verification'],
        'school' => ['staff_verification'],
        'commerce' => ['mkt_submissions'],
    ];

    /** @var list<string> */
    private const array FORBIDDEN_PAYLOAD_FIELDS = [
        'original_body',
        'replacement_body',
        'content_out',
        'latest_file_ref',
        'snapshot',
        'body',
    ];

    public function __construct(
        private TenantContext $tenant,
        private HeldReviewAuthorityPort $authorityPort,
        private HeldReviewObjectObserverPort $objectObserverPort,
        private HeldReviewPostApprovalRevokePort $postApprovalRevokePort,
        private AuditPort $audit,
        private EventBus $events,
        private EventRegistry $registry,
        private SettingsPort $settings,
    ) {}

    /**
     * M2: Authorized human reviewer snapshot read for a held object.
     * Requires explicit `read` authority, verifies full target tuple and `Q != C`, enforces
     * snapshot TTL, and commits pre-disclosure audit via AuditPort::sensitiveRead before disclosing body.
     *
     * @param  array<string, mixed>  $targetTuple
     */
    public function readHeldSnapshot(
        string $heldId,
        #[SensitiveParameter] string $credential,
        array $targetTuple,
        ?CarbonImmutable $at = null,
    ): string {
        if (DB::transactionLevel() !== 0) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/transaction', 'Ambient SQL transaction is forbidden for held snapshot read.');
        }

        $tuple = $this->normalizeTargetTuple($targetTuple);
        if ($tuple['held_id'] !== strtolower(trim($heldId))) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/held_id', 'held_id mismatch between argument and target_tuple.');
        }

        $auth = $this->observeAuthority($credential, 'read', $tuple, $at);

        $verdict = PrescreenVerdict::query()->find($tuple['prescreen_id']);
        $held = HeldContent::query()->find($tuple['held_id']);
        if ($verdict === null || $held === null) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/held_id', 'Held content or prescreen verdict does not exist.');
        }
        $this->assertTupleMatchesState($tuple, $verdict, $held);

        if ($held->status !== HeldContentStatus::Held || $verdict->verdict !== 'held' || $verdict->status !== 'active') {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/held_id', 'Held snapshot is no longer in pending held state.');
        }

        $now = $at ?? CarbonImmutable::now('UTC');
        $ttlHoursRaw = $this->settings->resolve(key: 'mod.pending_snapshot_ttl_hours');
        if (! is_numeric($ttlHoursRaw) || (int) $ttlHoursRaw <= 0) {
            throw new \InvalidArgumentException('mod.pending_snapshot_ttl_hours must be a positive integer.');
        }
        $ttlHours = (int) $ttlHoursRaw;
        if ($held->created_at !== null && $now->greaterThan($held->created_at->addHours($ttlHours))) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/held_id', 'Held snapshot TTL has expired.');
        }

        $record = new AuditRecord(
            action: 'moderation.held_review.snapshot_read',
            actorId: $auth['actor_id'],
            actorRole: 'moderator',
            schoolId: $tuple['school_id'],
            panel: 'moderation.held_review',
            accessKind: 'read',
            objectType: 'mod_held_content',
            objectId: $tuple['held_id'],
            payload: [
                'prescreen_id' => $tuple['prescreen_id'],
                'held_id' => $tuple['held_id'],
                'case_id' => $tuple['case_id'],
                'owner' => $tuple['owner'],
                'object_type' => $tuple['object_type'],
                'object_id' => $tuple['object_id'],
                'object_revision' => $tuple['object_revision'],
                'authority_receipt_ref' => $auth['authority_receipt_ref'],
            ],
            createdAt: $now->toDateTimeImmutable(),
        );

        $body = $this->audit->sensitiveRead(record: $record, read: function () use ($tuple): string {
            return DB::transaction(function () use ($tuple): string {
                $lockedVerdict = PrescreenVerdict::query()->whereKey($tuple['prescreen_id'])->lockForUpdate()->firstOrFail();
                $lockedHeld = HeldContent::query()->whereKey($tuple['held_id'])->lockForUpdate()->firstOrFail();
                $this->assertTupleMatchesState($tuple, $lockedVerdict, $lockedHeld);
                if ($lockedHeld->status !== HeldContentStatus::Held || $lockedVerdict->verdict !== 'held') {
                    throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/held_id', 'Held content was resolved before snapshot read.');
                }

                $rawBody = (string) $lockedHeld->original_body;
                if (! hash_equals($tuple['content_hash'], hash('sha256', $rawBody))) {
                    throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/content_hash', 'Held snapshot body hash does not match target content_hash.');
                }

                return $rawBody;
            });
        });

        if (! is_string($body)) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/held_id', 'Snapshot read failed.');
        }

        return $body;
    }

    /**
     * M0–M6: Permanent human held-review decision (`allow` or `reject`).
     *
     * @param  array<string, mixed>  $payload
     * @param  (callable(): void)|null  $beforeCommitHook
     * @param  (callable(string): void)|null  $afterStepHook
     * @return array<string, mixed>
     */
    public function decide(
        string $callerService,
        string $commandId,
        #[SensitiveParameter] string $credential,
        array $payload,
        ?CarbonImmutable $at = null,
        ?callable $beforeCommitHook = null,
        ?callable $afterStepHook = null,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/transaction', 'Ambient SQL transaction is forbidden for held-review decision.');
        }

        $caller = $this->requireCaller($callerService);
        $cmdId = $this->requireUuid($commandId, 'command_id');
        $this->assertNoForbiddenPayloadFields($payload);

        $disposition = is_string($payload['disposition'] ?? null) ? trim($payload['disposition']) : '';
        if (! in_array($disposition, ['allow', 'reject'], true)) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/disposition', 'Disposition must be allow or reject.');
        }

        $reasonCode = isset($payload['reason_code']) && is_string($payload['reason_code']) ? trim($payload['reason_code']) : null;
        $reasonNote = isset($payload['reason_note']) && is_string($payload['reason_note']) ? trim($payload['reason_note']) : null;
        if ($disposition === 'reject' && ($reasonCode === null || $reasonCode === '' || $reasonNote === null || $reasonNote === '')) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/reason_code', 'Reject disposition requires non-empty reason_code and reason_note.');
        }

        $rawTuple = is_array($payload['target'] ?? null) ? $payload['target'] : $payload;
        $tuple = $this->normalizeTargetTuple($rawTuple);

        // Step 1: Observe reviewer authority outside SQL
        $auth1 = $this->observeAuthority($credential, 'decide', $tuple, $at);
        if (isset($payload['actor_id']) && strtolower(trim((string) $payload['actor_id'])) !== $auth1['actor_id']) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/actor_id', 'Payload actor_id substitution is forbidden.');
        }

        $inputHash = $this->computeInputHash('decide', $auth1['actor_id'], $tuple, $disposition, $reasonCode, $reasonNote, null);

        // Check if command_id was already committed
        $existingDecision = HeldReviewDecision::query()
            ->where('caller_service', $caller)
            ->where('command_id', $cmdId)
            ->first();
        if ($existingDecision !== null) {
            return $this->replayCommittedDecision($existingDecision, $auth1['actor_id'], 'decide', $inputHash);
        }

        // Step 2: Record pre-commit admission in its own short transaction before external preparation (M5)
        $admission = $this->recordOrValidateAdmission(
            caller: $caller,
            commandId: $cmdId,
            operation: 'decide',
            actorId: $auth1['actor_id'],
            schoolId: $tuple['school_id'],
            inputHash: $inputHash,
            targetTuple: $tuple,
            at: $at ?? CarbonImmutable::now('UTC'),
        );
        if ($admission->status === 'committed' && $admission->decision_id !== null) {
            $committed = HeldReviewDecision::query()->findOrFail($admission->decision_id);

            return $this->replayCommittedDecision($committed, $auth1['actor_id'], 'decide', $inputHash);
        }

        // Step 3: Observe current object basis at owner outside SQL (M4)
        $this->observeAndVerifyOwnerObject($tuple, requireAwaitingHeld: true);

        // Step 4: Final authority refresh outside SQL right before commit transaction
        $auth2 = $this->observeAuthority($credential, 'decide', $tuple, $at);
        if (
            $auth2['actor_id'] !== $auth1['actor_id']
            || $auth2['authority_policy_version'] !== $auth1['authority_policy_version']
            || $auth2['authority_grant_version'] !== $auth1['authority_grant_version']
        ) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/authority', 'Reviewer authority changed during decision admission.');
        }

        // Step 5: Single atomic SQL transaction
        /** @var HeldReviewDecision $decision */
        $decision = DB::transaction(function () use (
            $caller,
            $cmdId,
            $tuple,
            $disposition,
            $reasonCode,
            $reasonNote,
            $inputHash,
            $auth2,
            $admission,
            $at,
            $beforeCommitHook,
            $afterStepHook,
        ): HeldReviewDecision {
            $this->lockObjectTuple($tuple);

            if ($beforeCommitHook !== null) {
                $beforeCommitHook();
            }

            $commitNow = $beforeCommitHook !== null ? CarbonImmutable::now('UTC') : ($at ?? CarbonImmutable::now('UTC'));
            if (! $commitNow->lt($auth2['expires_at'])) {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/authority', 'Reviewer authority observation window expired before commit.');
            }

            $lockedAdmission = HeldReviewAdmission::query()->whereKey($admission->id)->lockForUpdate()->firstOrFail();
            if ($lockedAdmission->status === 'committed' && $lockedAdmission->decision_id !== null) {
                return HeldReviewDecision::query()->findOrFail($lockedAdmission->decision_id);
            }

            $verdict = PrescreenVerdict::query()->whereKey($tuple['prescreen_id'])->lockForUpdate()->first();
            $held = HeldContent::query()->whereKey($tuple['held_id'])->lockForUpdate()->first();
            if ($verdict === null || $held === null) {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/prescreen_id', 'Held content or prescreen verdict is missing.');
            }

            $this->assertTupleMatchesState($tuple, $verdict, $held);
            if ($verdict->verdict !== 'held' || $verdict->status !== 'active' || $held->status !== HeldContentStatus::Held) {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/verdict', 'Target object is no longer in held review state.');
            }

            $beforeRevision = $verdict->revision;
            $afterRevision = $beforeRevision + 1;
            $newVerdictValue = $disposition === 'allow' ? 'allowed' : 'rejected';
            $decisionId = (string) Str::uuid7();

            $receipt = [
                'decision_id' => $decisionId,
                'command_id' => $cmdId,
                'caller_service' => $caller,
                'operation' => 'decide',
                'decision_kind' => 'human',
                'actor_id' => $auth2['actor_id'],
                'school_id' => $tuple['school_id'],
                'owner' => $tuple['owner'],
                'object_type' => $tuple['object_type'],
                'object_id' => $tuple['object_id'],
                'object_revision' => $tuple['object_revision'],
                'content_hash' => $tuple['content_hash'],
                'prescreen_id' => $tuple['prescreen_id'],
                'held_id' => $tuple['held_id'],
                'case_id' => $tuple['case_id'],
                'policy_version' => $tuple['policy_version'],
                'before_verdict_revision' => $beforeRevision,
                'after_verdict_revision' => $afterRevision,
                'disposition' => $disposition,
                'verdict' => $newVerdictValue,
                'status' => 'active',
                'reason_code' => $reasonCode,
                'reason_note' => $reasonNote,
                'predecessor_decision_id' => null,
                'authority_issuer' => $auth2['authority_issuer'],
                'authority_policy_version' => $auth2['authority_policy_version'],
                'authority_grant_version' => $auth2['authority_grant_version'],
                'authority_assignment_ref' => $auth2['authority_assignment_ref'],
                'authority_receipt_ref' => $auth2['authority_receipt_ref'],
                'input_hash' => $inputHash,
                'committed_at' => $commitNow->toIso8601ZuluString(),
            ];

            $created = HeldReviewDecision::query()->create([
                'id' => $decisionId,
                'command_id' => $cmdId,
                'caller_service' => $caller,
                'operation' => 'decide',
                'decision_kind' => 'human',
                'actor_id' => $auth2['actor_id'],
                'school_id' => $tuple['school_id'],
                'owner' => $tuple['owner'],
                'object_type' => $tuple['object_type'],
                'object_id' => $tuple['object_id'],
                'object_revision' => $tuple['object_revision'],
                'content_hash' => $tuple['content_hash'],
                'prescreen_id' => $tuple['prescreen_id'],
                'held_id' => $tuple['held_id'],
                'case_id' => $tuple['case_id'],
                'policy_version' => $tuple['policy_version'],
                'before_verdict_revision' => $beforeRevision,
                'after_verdict_revision' => $afterRevision,
                'disposition' => $disposition,
                'reason_code' => $reasonCode,
                'reason_note' => $reasonNote,
                'predecessor_decision_id' => null,
                'superseded_by_decision_id' => null,
                'authority_issuer' => $auth2['authority_issuer'],
                'authority_policy_version' => $auth2['authority_policy_version'],
                'authority_grant_version' => $auth2['authority_grant_version'],
                'authority_assignment_ref' => $auth2['authority_assignment_ref'],
                'authority_receipt_ref' => $auth2['authority_receipt_ref'],
                'input_hash' => $inputHash,
                'receipt' => $receipt,
                'committed_at' => $commitNow,
            ]);
            if ($afterStepHook !== null) {
                $afterStepHook('decision');
            }

            $held->forceFill([
                'status' => HeldContentStatus::Resolved,
                'resolved_by' => $auth2['actor_id'],
                'resolved_at' => $commitNow,
            ])->save();
            if ($afterStepHook !== null) {
                $afterStepHook('held');
            }

            $reasons = $verdict->reasons ?? [];
            if ($reasonCode !== null && $reasonCode !== '' && ! in_array($reasonCode, $reasons, true)) {
                $reasons[] = $reasonCode;
            }

            $verdict->forceFill([
                'verdict' => $newVerdictValue,
                'status' => 'active',
                'revision' => $afterRevision,
                'reasons' => $reasons,
            ])->save();
            if ($afterStepHook !== null) {
                $afterStepHook('verdict');
            }

            $this->audit->write(new AuditRecord(
                action: 'moderation.held_review.decided',
                actorId: $auth2['actor_id'],
                schoolId: $tuple['school_id'],
                objectType: 'mod_prescreen_verdicts',
                objectId: $verdict->id,
                payload: [
                    'decision_id' => $decisionId,
                    'command_id' => $cmdId,
                    'held_id' => $held->id,
                    'disposition' => $disposition,
                    'verdict' => $newVerdictValue,
                    'before_verdict_revision' => $beforeRevision,
                    'after_verdict_revision' => $afterRevision,
                    'authority_receipt_ref' => $auth2['authority_receipt_ref'],
                ],
                createdAt: $commitNow->toDateTimeImmutable(),
            ));
            if ($afterStepHook !== null) {
                $afterStepHook('audit');
            }

            $this->events->publish(new ModerationHeldReviewDecided(
                tenant: $this->tenant,
                registry: $this->registry,
                payload: array_filter([
                    'decision_id' => $decisionId,
                    'verdict_id' => $verdict->id,
                    'held_id' => $held->id,
                    'owner' => $tuple['owner'],
                    'object_revision' => $tuple['object_revision'],
                    'verdict' => $newVerdictValue,
                    'revision' => $afterRevision,
                    'school_id' => $tuple['school_id'],
                ], static fn (mixed $value): bool => $value !== null),
                actor: ['type' => 'user', 'id' => $auth2['actor_id']],
            ));
            if ($afterStepHook !== null) {
                $afterStepHook('outbox');
            }

            $lockedAdmission->update([
                'status' => 'committed',
                'decision_id' => $decisionId,
            ]);
            if ($afterStepHook !== null) {
                $afterStepHook('admission');
            }

            return $created;
        });

        return $this->formatDecisionResponse($decision, replayed: false);
    }

    /**
     * M0 / M7: Explicit human correction of a prior held-review decision.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function correct(
        string $callerService,
        string $commandId,
        #[SensitiveParameter] string $credential,
        array $payload,
        ?CarbonImmutable $at = null,
    ): array {
        return $this->appendFollowUpDecision(
            operation: 'correct',
            callerService: $callerService,
            commandId: $commandId,
            credential: $credential,
            payload: $payload,
            at: $at,
        );
    }

    /**
     * M0 / M7: Explicit human revocation of a prior held-review decision.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function revoke(
        string $callerService,
        string $commandId,
        #[SensitiveParameter] string $credential,
        array $payload,
        ?CarbonImmutable $at = null,
    ): array {
        return $this->appendFollowUpDecision(
            operation: 'revoke',
            callerService: $callerService,
            commandId: $commandId,
            credential: $credential,
            payload: $payload,
            at: $at,
        );
    }

    /**
     * M6: Decision status & reconciliation query. Separates immutable historical receipt
     * from current live verdict applicability (`current`).
     *
     * @param  array<string, mixed>  $targetTuple
     * @return array<string, mixed>
     */
    public function decisionStatus(
        string $callerService,
        string $commandId,
        #[SensitiveParameter] string $credential,
        array $targetTuple,
        string $action = 'decision-status',
        ?CarbonImmutable $at = null,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/transaction', 'Ambient SQL transaction is forbidden for decisionStatus.');
        }

        if (! in_array($action, ['decision-status', 'reconcile'], true)) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/action', 'Unsupported status action.');
        }

        $caller = $this->requireCaller($callerService);
        $cmdId = $this->requireUuid($commandId, 'command_id');
        $tuple = $this->normalizeTargetTuple($targetTuple);

        $auth = $this->observeAuthority($credential, $action, $tuple, $at);

        $decision = HeldReviewDecision::query()
            ->where('caller_service', $caller)
            ->where('command_id', $cmdId)
            ->first();

        if ($decision === null) {
            throw new BoundaryRejected(BoundaryRejected::NOT_FOUND, '/command_id', 'Held review decision not found for command_id.');
        }

        if ($action === 'decision-status' && $decision->actor_id !== $auth['actor_id']) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/actor_id', 'decision-status requires original decision actor or reconcile authority.');
        }

        return $this->formatDecisionResponse($decision, replayed: true);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function appendFollowUpDecision(
        string $operation,
        string $callerService,
        string $commandId,
        #[SensitiveParameter] string $credential,
        array $payload,
        ?CarbonImmutable $at,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/transaction', "Ambient SQL transaction is forbidden for held-review {$operation}.");
        }

        $caller = $this->requireCaller($callerService);
        $cmdId = $this->requireUuid($commandId, 'command_id');
        $this->assertNoForbiddenPayloadFields($payload);

        $predecessorId = $this->requireUuid($payload['predecessor_decision_id'] ?? null, 'predecessor_decision_id');
        $reasonCode = isset($payload['reason_code']) && is_string($payload['reason_code']) ? trim($payload['reason_code']) : '';
        $reasonNote = isset($payload['reason_note']) && is_string($payload['reason_note']) ? trim($payload['reason_note']) : '';
        if ($reasonCode === '' || $reasonNote === '') {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/reason_code', "{$operation} requires non-empty reason_code and reason_note.");
        }

        $disposition = $operation === 'revoke'
            ? 'revoke'
            : (is_string($payload['disposition'] ?? null) ? trim($payload['disposition']) : '');
        if ($operation === 'correct' && ! in_array($disposition, ['allow', 'reject'], true)) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/disposition', 'Correction disposition must be allow or reject.');
        }

        $rawTuple = is_array($payload['target'] ?? null) ? $payload['target'] : $payload;
        $tuple = $this->normalizeTargetTuple($rawTuple);

        $auth1 = $this->observeAuthority($credential, $operation, $tuple, $at);
        if (isset($payload['actor_id']) && strtolower(trim((string) $payload['actor_id'])) !== $auth1['actor_id']) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/actor_id', 'Payload actor_id substitution is forbidden.');
        }

        $inputHash = $this->computeInputHash($operation, $auth1['actor_id'], $tuple, $disposition, $reasonCode, $reasonNote, $predecessorId);

        $existingDecision = HeldReviewDecision::query()
            ->where('caller_service', $caller)
            ->where('command_id', $cmdId)
            ->first();
        if ($existingDecision !== null) {
            return $this->replayCommittedDecision($existingDecision, $auth1['actor_id'], $operation, $inputHash);
        }

        $predecessor = HeldReviewDecision::query()->find($predecessorId);
        if ($predecessor === null || $predecessor->prescreen_id !== $tuple['prescreen_id']) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/predecessor_decision_id', 'Predecessor decision does not match target prescreen_id.');
        }

        $admission = $this->recordOrValidateAdmission(
            caller: $caller,
            commandId: $cmdId,
            operation: $operation,
            actorId: $auth1['actor_id'],
            schoolId: $tuple['school_id'],
            inputHash: $inputHash,
            targetTuple: $tuple,
            at: $at ?? CarbonImmutable::now('UTC'),
        );
        if ($admission->status === 'committed' && $admission->decision_id !== null) {
            $committed = HeldReviewDecision::query()->findOrFail($admission->decision_id);

            return $this->replayCommittedDecision($committed, $auth1['actor_id'], $operation, $inputHash);
        }

        $observedObject = $this->observeAndVerifyOwnerObject($tuple, requireAwaitingHeld: false);

        // M7 gate: if revoking or reversing an already-approved decision after owner consumed approval,
        // require the post-approval revoke port (which fails closed until M7 downstream recall is wired).
        if (
            $predecessor->disposition === 'allow'
            && ($operation === 'revoke' || $disposition === 'reject')
            && ($observedObject['awaiting_held_resolution'] ?? false) === false
        ) {
            $this->postApprovalRevokePort->enforcePostApprovalRevoke($tuple, $predecessor->id, $reasonCode);
        }

        $auth2 = $this->observeAuthority($credential, $operation, $tuple, $at);
        if (
            $auth2['actor_id'] !== $auth1['actor_id']
            || $auth2['authority_policy_version'] !== $auth1['authority_policy_version']
            || $auth2['authority_grant_version'] !== $auth1['authority_grant_version']
        ) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/authority', 'Reviewer authority changed during follow-up admission.');
        }

        /** @var HeldReviewDecision $decision */
        $decision = DB::transaction(function () use (
            $operation,
            $caller,
            $cmdId,
            $tuple,
            $predecessorId,
            $disposition,
            $reasonCode,
            $reasonNote,
            $inputHash,
            $auth2,
            $admission,
            $at,
        ): HeldReviewDecision {
            $this->lockObjectTuple($tuple);

            $commitNow = $at ?? CarbonImmutable::now('UTC');
            if (! $commitNow->lt($auth2['expires_at'])) {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/authority', 'Reviewer authority observation window expired before commit.');
            }

            $lockedAdmission = HeldReviewAdmission::query()->whereKey($admission->id)->lockForUpdate()->firstOrFail();
            if ($lockedAdmission->status === 'committed' && $lockedAdmission->decision_id !== null) {
                return HeldReviewDecision::query()->findOrFail($lockedAdmission->decision_id);
            }

            $lockedPredecessor = HeldReviewDecision::query()->whereKey($predecessorId)->lockForUpdate()->first();
            $verdict = PrescreenVerdict::query()->whereKey($tuple['prescreen_id'])->lockForUpdate()->first();
            $held = HeldContent::query()->whereKey($tuple['held_id'])->lockForUpdate()->first();

            if ($lockedPredecessor === null || $verdict === null || $held === null) {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/predecessor_decision_id', 'Predecessor decision, verdict, or held row is missing.');
            }

            if ($lockedPredecessor->superseded_by_decision_id !== null) {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/predecessor_decision_id', 'Predecessor decision has already been superseded.');
            }

            $this->assertTupleMatchesState($tuple, $verdict, $held);

            if ((int) $lockedPredecessor->after_verdict_revision !== (int) $verdict->revision) {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/predecessor_decision_id', 'Predecessor decision after_verdict_revision does not match current verdict revision.');
            }

            if (
                $operation === 'revoke'
                && (
                    $lockedPredecessor->disposition !== 'allow'
                    || $verdict->verdict !== 'allowed'
                    || $verdict->status !== 'active'
                )
            ) {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/operation', 'Only an active allowed decision can be revoked.');
            }

            $beforeRevision = $verdict->revision;
            $afterRevision = $beforeRevision + 1;
            $newVerdictValue = $disposition === 'allow' ? 'allowed' : 'rejected';
            $newStatusValue = $operation === 'revoke' ? 'revoked' : 'active';
            $decisionId = (string) Str::uuid7();

            $receipt = [
                'decision_id' => $decisionId,
                'command_id' => $cmdId,
                'caller_service' => $caller,
                'operation' => $operation,
                'decision_kind' => 'human',
                'actor_id' => $auth2['actor_id'],
                'school_id' => $tuple['school_id'],
                'owner' => $tuple['owner'],
                'object_type' => $tuple['object_type'],
                'object_id' => $tuple['object_id'],
                'object_revision' => $tuple['object_revision'],
                'content_hash' => $tuple['content_hash'],
                'prescreen_id' => $tuple['prescreen_id'],
                'held_id' => $tuple['held_id'],
                'case_id' => $tuple['case_id'],
                'policy_version' => $tuple['policy_version'],
                'before_verdict_revision' => $beforeRevision,
                'after_verdict_revision' => $afterRevision,
                'disposition' => $disposition,
                'verdict' => $newVerdictValue,
                'status' => $newStatusValue,
                'reason_code' => $reasonCode,
                'reason_note' => $reasonNote,
                'predecessor_decision_id' => $lockedPredecessor->id,
                'authority_issuer' => $auth2['authority_issuer'],
                'authority_policy_version' => $auth2['authority_policy_version'],
                'authority_grant_version' => $auth2['authority_grant_version'],
                'authority_assignment_ref' => $auth2['authority_assignment_ref'],
                'authority_receipt_ref' => $auth2['authority_receipt_ref'],
                'input_hash' => $inputHash,
                'committed_at' => $commitNow->toIso8601ZuluString(),
            ];

            $created = HeldReviewDecision::query()->create([
                'id' => $decisionId,
                'command_id' => $cmdId,
                'caller_service' => $caller,
                'operation' => $operation,
                'decision_kind' => 'human',
                'actor_id' => $auth2['actor_id'],
                'school_id' => $tuple['school_id'],
                'owner' => $tuple['owner'],
                'object_type' => $tuple['object_type'],
                'object_id' => $tuple['object_id'],
                'object_revision' => $tuple['object_revision'],
                'content_hash' => $tuple['content_hash'],
                'prescreen_id' => $tuple['prescreen_id'],
                'held_id' => $tuple['held_id'],
                'case_id' => $tuple['case_id'],
                'policy_version' => $tuple['policy_version'],
                'before_verdict_revision' => $beforeRevision,
                'after_verdict_revision' => $afterRevision,
                'disposition' => $disposition,
                'reason_code' => $reasonCode,
                'reason_note' => $reasonNote,
                'predecessor_decision_id' => $lockedPredecessor->id,
                'superseded_by_decision_id' => null,
                'authority_issuer' => $auth2['authority_issuer'],
                'authority_policy_version' => $auth2['authority_policy_version'],
                'authority_grant_version' => $auth2['authority_grant_version'],
                'authority_assignment_ref' => $auth2['authority_assignment_ref'],
                'authority_receipt_ref' => $auth2['authority_receipt_ref'],
                'input_hash' => $inputHash,
                'receipt' => $receipt,
                'committed_at' => $commitNow,
            ]);

            $lockedPredecessor->update(['superseded_by_decision_id' => $decisionId]);

            $held->forceFill([
                'status' => HeldContentStatus::Resolved,
                'resolved_by' => $auth2['actor_id'],
                'resolved_at' => $commitNow,
            ])->save();

            $reasons = $verdict->reasons ?? [];
            if (! in_array($reasonCode, $reasons, true)) {
                $reasons[] = $reasonCode;
            }

            $verdict->forceFill([
                'verdict' => $newVerdictValue,
                'status' => $newStatusValue,
                'revision' => $afterRevision,
                'reasons' => $reasons,
                'revoke_reason' => $operation === 'revoke' ? $reasonCode : $verdict->revoke_reason,
                'revoked_at' => $operation === 'revoke' ? $commitNow : $verdict->revoked_at,
            ])->save();

            $auditAction = $operation === 'revoke' ? 'moderation.verdict.revoked' : 'moderation.held_review.corrected';
            $this->audit->write(new AuditRecord(
                action: $auditAction,
                actorId: $auth2['actor_id'],
                schoolId: $tuple['school_id'],
                objectType: 'mod_prescreen_verdicts',
                objectId: $verdict->id,
                payload: [
                    'decision_id' => $decisionId,
                    'predecessor_decision_id' => $lockedPredecessor->id,
                    'command_id' => $cmdId,
                    'operation' => $operation,
                    'disposition' => $disposition,
                    'before_verdict_revision' => $beforeRevision,
                    'after_verdict_revision' => $afterRevision,
                    'reason_code' => $reasonCode,
                ],
                createdAt: $commitNow->toDateTimeImmutable(),
            ));

            if ($operation === 'revoke') {
                $this->events->publish(new ModerationVerdictRevoked(
                    tenant: $this->tenant,
                    registry: $this->registry,
                    payload: array_filter([
                        'verdict_id' => $verdict->id,
                        'owner' => $tuple['owner'],
                        'object_revision' => $tuple['object_revision'],
                        'school_id' => $tuple['school_id'],
                    ], static fn (mixed $value): bool => $value !== null),
                    actor: ['type' => 'user', 'id' => $auth2['actor_id']],
                ));
            } else {
                $this->events->publish(new ModerationHeldReviewDecided(
                    tenant: $this->tenant,
                    registry: $this->registry,
                    payload: array_filter([
                        'decision_id' => $decisionId,
                        'verdict_id' => $verdict->id,
                        'held_id' => $held->id,
                        'owner' => $tuple['owner'],
                        'object_revision' => $tuple['object_revision'],
                        'verdict' => $newVerdictValue,
                        'revision' => $afterRevision,
                        'school_id' => $tuple['school_id'],
                    ], static fn (mixed $value): bool => $value !== null),
                    actor: ['type' => 'user', 'id' => $auth2['actor_id']],
                ));
            }

            $lockedAdmission->update([
                'status' => 'committed',
                'decision_id' => $decisionId,
            ]);

            return $created;
        });

        return $this->formatDecisionResponse($decision, replayed: false);
    }

    /**
     * @param  array<string, mixed>  $tuple
     * @return array{
     *   actor_id: string,
     *   authority_issuer: string,
     *   authority_policy_version: string,
     *   authority_grant_version: string,
     *   authority_assignment_ref: string|null,
     *   authority_receipt_ref: string,
     *   observed_at: CarbonImmutable,
     *   expires_at: CarbonImmutable
     * }
     */
    private function observeAuthority(
        #[SensitiveParameter] string $credential,
        string $action,
        array $tuple,
        ?CarbonImmutable $at,
    ): array {
        if (trim($credential) === '') {
            throw new BoundaryRejected(BoundaryRejected::UNAUTHENTICATED, '/credential', 'Ephemeral moderation reviewer credential is required.');
        }

        $observed = $this->authorityPort->observeReviewerAuthority($credential, $action, $tuple, $at);
        $actorId = $this->requireUuid($observed['actor_id'] ?? null, 'actor_id');
        $issuer = isset($observed['authority_issuer']) && is_string($observed['authority_issuer']) ? trim($observed['authority_issuer']) : '';
        $policyVersion = isset($observed['authority_policy_version']) && is_string($observed['authority_policy_version']) ? trim($observed['authority_policy_version']) : '';
        $grantVersion = isset($observed['authority_grant_version']) && is_string($observed['authority_grant_version']) ? trim($observed['authority_grant_version']) : '';
        $receiptRef = isset($observed['authority_receipt_ref']) && is_string($observed['authority_receipt_ref']) ? trim($observed['authority_receipt_ref']) : '';
        $observedAt = $observed['observed_at'] ?? null;
        $expiresAt = $observed['expires_at'] ?? null;

        if (
            $issuer === ''
            || $policyVersion === ''
            || $grantVersion === ''
            || $receiptRef === ''
            || ! $observedAt instanceof CarbonImmutable
            || ! $expiresAt instanceof CarbonImmutable
        ) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/authority', 'Authority port returned incomplete reviewer proof.');
        }

        $now = $at ?? CarbonImmutable::now('UTC');
        if (! $now->lt($expiresAt)) {
            throw new BoundaryRejected(BoundaryRejected::UNAUTHENTICATED, '/credential', 'Reviewer credential or authority proof is expired.');
        }

        return [
            'actor_id' => $actorId,
            'authority_issuer' => $issuer,
            'authority_policy_version' => $policyVersion,
            'authority_grant_version' => $grantVersion,
            'authority_assignment_ref' => isset($observed['authority_assignment_ref']) && is_string($observed['authority_assignment_ref'])
                ? trim($observed['authority_assignment_ref'])
                : null,
            'authority_receipt_ref' => $receiptRef,
            'observed_at' => $observedAt,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $tuple
     * @return array<string, mixed>
     */
    private function observeAndVerifyOwnerObject(array $tuple, bool $requireAwaitingHeld): array
    {
        $observed = $this->objectObserverPort->observeCurrentObject(
            owner: $tuple['owner'],
            objectType: $tuple['object_type'],
            objectId: $tuple['object_id'],
            schoolId: $tuple['school_id'],
        );

        if (
            ($observed['owner'] ?? null) !== $tuple['owner']
            || ($observed['object_type'] ?? null) !== $tuple['object_type']
            || ($observed['object_id'] ?? null) !== $tuple['object_id']
            || ($observed['school_id'] ?? null) !== $tuple['school_id']
        ) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/target', 'Observed owner object identity or scope mismatch.');
        }

        if (
            ($observed['object_revision'] ?? null) !== $tuple['object_revision']
            || strtolower((string) ($observed['content_hash'] ?? '')) !== $tuple['content_hash']
        ) {
            throw new BoundaryRejected(BoundaryRejected::STALE, '/target/object_revision', 'Observed owner object revision or content_hash has advanced.');
        }

        if ($requireAwaitingHeld && ($observed['awaiting_held_resolution'] ?? false) !== true) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/target', 'Owner object is no longer awaiting held review resolution.');
        }

        return $observed;
    }

    /**
     * @param  array<string, mixed>  $targetTuple
     */
    private function recordOrValidateAdmission(
        string $caller,
        string $commandId,
        string $operation,
        string $actorId,
        ?string $schoolId,
        string $inputHash,
        array $targetTuple,
        CarbonImmutable $at,
    ): HeldReviewAdmission {
        return DB::transaction(function () use (
            $caller,
            $commandId,
            $operation,
            $actorId,
            $schoolId,
            $inputHash,
            $targetTuple,
            $at,
        ): HeldReviewAdmission {
            $existing = HeldReviewAdmission::query()
                ->where('caller_service', $caller)
                ->where('command_id', $commandId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ($existing->actor_id !== $actorId) {
                    throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/actor_id', 'Command ID already admitted for a different actor.');
                }
                if ($existing->operation !== $operation || $existing->input_hash !== $inputHash) {
                    throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/command_id', 'Command ID replay payload mismatch.');
                }

                return $existing;
            }

            return HeldReviewAdmission::query()->create([
                'id' => (string) Str::uuid7(),
                'caller_service' => $caller,
                'command_id' => $commandId,
                'operation' => $operation,
                'actor_id' => $actorId,
                'school_id' => $schoolId,
                'input_hash' => $inputHash,
                'target_tuple' => $targetTuple,
                'status' => 'admitted',
                'decision_id' => null,
                'created_at' => $at,
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function replayCommittedDecision(
        HeldReviewDecision $decision,
        string $actorId,
        string $operation,
        string $inputHash,
    ): array {
        if ($decision->actor_id !== $actorId) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/actor_id', 'Command ID was committed by a different actor.');
        }
        if ($decision->operation !== $operation || $decision->input_hash !== $inputHash) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/command_id', 'Command ID was committed with a different payload.');
        }

        return $this->formatDecisionResponse($decision, replayed: true);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatDecisionResponse(HeldReviewDecision $decision, bool $replayed): array
    {
        $verdict = PrescreenVerdict::query()->find($decision->prescreen_id);
        $newerExists = $verdict === null ? true : PrescreenVerdict::query()
            ->where('owner', $verdict->owner)
            ->where('object_type', $verdict->object_type)
            ->where('object_id', $verdict->object_id)
            ->where('object_revision', '>', $verdict->object_revision)
            ->exists();

        $isCurrent = $verdict !== null
            && ! $newerExists
            && $verdict->policy_version === PrescreenDecisions::POLICY_VERSION
            && $verdict->revision === $decision->after_verdict_revision
            && $decision->superseded_by_decision_id === null
            && $verdict->status === 'active'
            && in_array($verdict->verdict, ['allowed', 'rejected'], true);

        return [
            'decision_id' => $decision->id,
            'command_id' => $decision->command_id,
            'operation' => $decision->operation,
            'decision_kind' => $decision->decision_kind,
            'actor_id' => $decision->actor_id,
            'prescreen_id' => $decision->prescreen_id,
            'held_id' => $decision->held_id,
            'disposition' => $decision->disposition,
            'before_verdict_revision' => $decision->before_verdict_revision,
            'after_verdict_revision' => $decision->after_verdict_revision,
            'input_hash' => $decision->input_hash,
            'replayed' => $replayed,
            'receipt' => $decision->receipt,
            'current' => $isCurrent,
            'current_verdict' => $verdict?->verdict,
            'current_status' => $verdict?->status,
            'current_verdict_revision' => $verdict?->revision,
            'superseded_by_decision_id' => $decision->superseded_by_decision_id,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{
     *   owner: string,
     *   object_type: string,
     *   object_id: string,
     *   object_revision: int,
     *   content_hash: string,
     *   prescreen_id: string,
     *   held_id: string,
     *   case_id: string|null,
     *   school_id: string|null,
     *   policy_version: int,
     *   verdict_revision: int
     * }
     */
    private function normalizeTargetTuple(array $raw): array
    {
        $owner = is_string($raw['owner'] ?? null) ? trim($raw['owner']) : '';
        $objectType = is_string($raw['object_type'] ?? null) ? trim($raw['object_type']) : '';
        $objectId = is_string($raw['object_id'] ?? null) ? trim($raw['object_id']) : '';
        $objectRevision = $raw['object_revision'] ?? null;
        $contentHash = is_string($raw['content_hash'] ?? null) ? strtolower(trim($raw['content_hash'])) : '';
        $prescreenId = $this->requireUuid($raw['prescreen_id'] ?? null, 'prescreen_id');
        $heldId = $this->requireUuid($raw['held_id'] ?? null, 'held_id');
        $caseId = array_key_exists('case_id', $raw) && $raw['case_id'] !== null
            ? $this->requireUuid($raw['case_id'], 'case_id')
            : null;
        $schoolId = array_key_exists('school_id', $raw) && $raw['school_id'] !== null
            ? $this->requireUuid($raw['school_id'], 'school_id')
            : null;
        $policyVersion = $raw['policy_version'] ?? null;
        $verdictRevision = $raw['verdict_revision'] ?? null;

        if (
            ! in_array($objectType, self::OBJECT_TYPES[$owner] ?? [], true)
            || $objectId === ''
            || strlen($objectId) > 120
            || ! is_int($objectRevision)
            || $objectRevision < 0
            || preg_match('/^[0-9a-f]{64}$/', $contentHash) !== 1
            || ! is_int($policyVersion)
            || $policyVersion < 1
            || ! is_int($verdictRevision)
            || $verdictRevision < 1
        ) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/target', 'Invalid held-review target tuple.');
        }

        if ($caseId !== null && $caseId === $heldId) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/target/case_id', 'Held queue id Q must never be substituted as Report case_id C.');
        }

        if (in_array($owner, ['government', 'commerce'], true) && $schoolId !== null) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/target/school_id', 'Platform-scoped target tuple must have null school_id and acquires no school authority.');
        }

        $tenant = $this->tenant->key();
        if (
            ($tenant->type === 'platform' && $schoolId !== null)
            || ($tenant->type === 'school' && ($tenant->id === null || $schoolId !== strtolower($tenant->id)))
            || ! in_array($tenant->type, ['platform', 'school'], true)
        ) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/target/school_id', 'Target school_id does not match active tenant context.');
        }

        return [
            'owner' => $owner,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'object_revision' => $objectRevision,
            'content_hash' => $contentHash,
            'prescreen_id' => $prescreenId,
            'held_id' => $heldId,
            'case_id' => $caseId,
            'school_id' => $schoolId,
            'policy_version' => $policyVersion,
            'verdict_revision' => $verdictRevision,
        ];
    }

    /**
     * @param  array<string, mixed>  $tuple
     */
    private function assertTupleMatchesState(array $tuple, PrescreenVerdict $verdict, HeldContent $held): void
    {
        $verdictCaseId = is_string($verdict->case_id) && $verdict->case_id !== ''
            ? strtolower($verdict->case_id)
            : (is_string($held->case_id) && $held->case_id !== '' ? strtolower($held->case_id) : null);

        if (
            strtolower((string) $verdict->id) !== $tuple['prescreen_id']
            || strtolower((string) $held->request_id) !== $tuple['prescreen_id']
            || $verdict->owner !== $tuple['owner']
            || $verdict->object_type !== $tuple['object_type']
            || $verdict->object_id !== $tuple['object_id']
            || $verdict->school_id !== $tuple['school_id']
            || $held->school_id !== $tuple['school_id']
            || strtolower((string) $verdict->held_id) !== strtolower((string) $held->id)
            || strtolower((string) $held->id) !== $tuple['held_id']
            || $verdictCaseId !== $tuple['case_id']
            || $held->content_ref !== mb_substr($tuple['object_id'], 0, 40)
        ) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/target', 'Target tuple does not match persisted held/verdict linkage.');
        }

        if (
            $verdict->object_revision !== $tuple['object_revision']
            || strtolower($verdict->content_hash) !== $tuple['content_hash']
        ) {
            throw new BoundaryRejected(BoundaryRejected::STALE, '/target/object_revision', 'Target object_revision or content_hash does not match persisted verdict.');
        }

        if ($verdict->policy_version !== $tuple['policy_version'] || $verdict->policy_version !== PrescreenDecisions::POLICY_VERSION) {
            throw new BoundaryRejected(BoundaryRejected::STALE, '/target/policy_version', 'Target policy_version does not match current moderation policy.');
        }

        if ($verdict->revision !== $tuple['verdict_revision']) {
            throw new BoundaryRejected(BoundaryRejected::STALE, '/target/verdict_revision', 'Expected verdict_revision does not match persisted revision.');
        }
    }

    /**
     * @param  array<string, mixed>  $tuple
     */
    private function computeInputHash(
        string $operation,
        string $actorId,
        array $tuple,
        string $disposition,
        ?string $reasonCode,
        ?string $reasonNote,
        ?string $predecessorDecisionId,
    ): string {
        return hash('sha256', json_encode([
            'operation' => $operation,
            'actor_id' => $actorId,
            'target' => $tuple,
            'disposition' => $disposition,
            'reason_code' => $reasonCode,
            'reason_note' => $reasonNote,
            'predecessor_decision_id' => $predecessorDecisionId,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertNoForbiddenPayloadFields(array $payload): void
    {
        foreach (self::FORBIDDEN_PAYLOAD_FIELDS as $field) {
            if (array_key_exists($field, $payload)) {
                throw new BoundaryRejected(BoundaryRejected::INVALID, "/{$field}", "Forbidden payload field [{$field}] is not accepted by held-review decision.");
            }
        }
        if (is_array($payload['target'] ?? null)) {
            foreach (self::FORBIDDEN_PAYLOAD_FIELDS as $field) {
                if (array_key_exists($field, $payload['target'])) {
                    throw new BoundaryRejected(BoundaryRejected::INVALID, "/target/{$field}", "Forbidden target field [{$field}] is not accepted by held-review decision.");
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $tuple
     */
    private function lockObjectTuple(array $tuple): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $key = 'moderation.prescreen:'.json_encode([$tuple['owner'], $tuple['object_type'], $tuple['object_id']], JSON_THROW_ON_ERROR);
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
        }
    }

    private function requireCaller(string $callerService): string
    {
        $trimmed = trim($callerService);
        if (! in_array($trimmed, ['community', 'content', 'marketplace', 'classroom', 'moderation', 'government', 'identity', 'school', 'commerce'], true)) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/caller_service', 'Unrecognized caller_service for held-review decision.');
        }

        return $trimmed;
    }

    private function requireUuid(mixed $value, string $field): string
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, "/{$field}", "Field [{$field}] must be a valid UUID.");
        }

        return strtolower($value);
    }
}
