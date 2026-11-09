<?php

declare(strict_types=1);

namespace Platform\Application\Lifecycle;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\LifecycleAuthorityPort;
use Platform\Domain\Erasure\ErasureStatus;
use Platform\Domain\Lifecycle\LifecycleOwners;
use Platform\Domain\Models\ErasureRequest;
use Platform\Domain\Models\LifecycleAcknowledgement;
use Platform\Domain\Models\LifecycleCommand;

/**
 * Qualifies remote consent/erasure cascade orchestration across LD1–LD3 (I23 S01–S04).
 *
 * Enforces requester authority, caller==owner ACK binding, full scope/receipt idempotency equality,
 * remote dispatch outside SQL transactions, bounded retry escalation to operator_needed, and honest
 * completion reporting (never claiming global completion when content or any required contour is missing/held).
 */
final readonly class QualifiedLifecycleCascade
{
    public function __construct(
        private LifecycleCoordinator $coordinator,
        private LifecycleAuthorityPort $authority,
    ) {}

    /**
     * Submit a lifecycle request after verifying LD1 requester authority and LD2 full scope replay equality (S01, S02).
     *
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $callerHints
     */
    public function submitQualified(
        string $callerService,
        string $subjectUserId,
        string $requestedBy,
        string $purpose,
        array $scope,
        ?string $schoolId,
        array $callerHints = [],
    ): ErasureRequest {
        // S01: Explicitly reject ParentLink, Teacher role, or unauthenticated subject-copied-to-requestedBy hints.
        if (($callerHints['rely_on_parent_link'] ?? false) === true
            || in_array($callerHints['actor_role'] ?? null, ['teacher', 'homeroom_teacher'], true)
            || ($callerHints['unverified_subject_copy'] ?? false) === true) {
            throw new AuthorizationException('LIFECYCLE_SUBMIT_UNAUTHORIZED_ROLE_OR_SYNTHETIC_REQUESTED_BY');
        }

        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Lifecycle submit requires external LD1 authority check outside an open SQL transaction.');
        }

        $decision = $this->authority->authorizeLifecycleSubmit(
            callerService: $callerService,
            requestedBy: $requestedBy,
            subjectUserId: $subjectUserId,
            purpose: $purpose,
            schoolId: $schoolId,
            scope: $scope,
        );
        if (! ($decision['allowed'] ?? false)) {
            throw new AuthorizationException('LIFECYCLE_SUBMIT_DENIED:'.($decision['reason'] ?? 'denied'));
        }

        $canonicalScope = $this->canonicalize($scope);

        // S02: Check if an open request exists for this subject and verify full scope + school_id equality.
        $open = ErasureRequest::query()
            ->where('subject_user_id', $subjectUserId)
            ->whereIn('status', ['received', 'in_progress', 'pending', 'blocked'])
            ->first();

        if ($open instanceof ErasureRequest) {
            if ($open->purpose !== $purpose
                || $open->school_id !== $schoolId
                || $this->canonicalize($open->scope ?? []) !== $canonicalScope) {
                throw new WireException(ErrorCode::IdempotencyConflict);
            }

            return $open;
        }

        return $this->coordinator->submit(
            subjectUserId: $subjectUserId,
            requestedBy: $requestedBy,
            purpose: $purpose,
            scope: $canonicalScope,
            schoolId: $schoolId,
        );
    }

    /**
     * Acknowledge a lifecycle command after verifying LD1 callerService === owner and LD2 full receipt equality (S01, S02).
     *
     * @param  list<string>  $entryIds
     * @return array{command_id: string, version: int, disposition: string, state: string}
     */
    public function acknowledgeQualified(
        string $callerService,
        string $owner,
        string $commandId,
        int $version,
        string $disposition,
        ?string $deletedAt = null,
        array $entryIds = [],
    ): array {
        // S01: Authenticated caller service MUST equal the acknowledged owner!
        if ($callerService !== $owner) {
            throw new AuthorizationException('LIFECYCLE_ACK_CALLER_OWNER_MISMATCH:'.$callerService.'!='.$owner);
        }

        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Lifecycle acknowledgement requires external LD1 verification outside an open SQL transaction.');
        }

        $auth = $this->authority->authorizeLifecycleAck(
            callerService: $callerService,
            owner: $owner,
            commandId: $commandId,
            version: $version,
        );
        if (! ($auth['allowed'] ?? false)) {
            throw new AuthorizationException('LIFECYCLE_ACK_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        $normalizedEntryIds = $entryIds === [] ? null : array_values($entryIds);

        // S02: Verify full receipt equality (disposition + deleted_at + entry_ids) when replaying an existing ACK.
        $existing = LifecycleAcknowledgement::query()
            ->where('command_id', $commandId)
            ->where('version', $version)
            ->first();

        if ($existing instanceof LifecycleAcknowledgement) {
            $existingEntries = $existing->entry_ids === null ? null : array_values($existing->entry_ids);
            if ($existing->disposition !== $disposition
                || $existing->deleted_at !== $deletedAt
                || $existingEntries !== $normalizedEntryIds) {
                throw new WireException(ErrorCode::IdempotencyConflict);
            }
        }

        return $this->coordinator->acknowledge(
            owner: $owner,
            commandId: $commandId,
            version: $version,
            disposition: $disposition,
            deletedAt: $deletedAt,
            entryIds: $entryIds,
        );
    }

    /**
     * Advance a held request to a new version (v1 -> v2) when a legal hold is released, preserving v1 history (S02, S06).
     */
    public function advanceOnHoldRelease(string $callerService, string $requestedBy, string $requestId): ErasureRequest
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Lifecycle version advance must run outside an open SQL transaction.');
        }

        /** @var ErasureRequest $request */
        $request = ErasureRequest::query()->findOrFail($requestId);
        $decision = $this->authority->authorizeLifecycleSubmit(
            callerService: $callerService,
            requestedBy: $requestedBy,
            subjectUserId: $request->subject_user_id,
            purpose: $request->purpose,
            schoolId: $request->school_id,
            scope: $request->scope ?? [],
        );
        if (! ($decision['allowed'] ?? false)) {
            throw new AuthorizationException('LIFECYCLE_ADVANCE_DENIED');
        }

        return $this->coordinator->advance($requestId);
    }

    /**
     * Dispatch pending remote commands outside SQL transactions and escalate exhausted retries to operator_needed (S03, S04).
     *
     * @return array{
     *     request_id: string,
     *     version: int,
     *     state: string,
     *     completion_status: 'completed_for_pinned_scope'|'blocked_or_pending'|'incomplete_unpinned_contours',
     *     unpinned_contours: list<string>,
     *     held_or_blocked_owners: list<string>,
     *     operator_needed_owners: list<string>,
     *     retained_exceptions: list<string>
     * }
     */
    public function dispatchRemoteAndEvaluate(string $requestId, int $maxAttempts = 3): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Remote lifecycle dispatch must run outside an open SQL transaction.');
        }

        /** @var ErasureRequest $request */
        $request = ErasureRequest::query()->findOrFail($requestId);
        $commands = LifecycleCommand::query()
            ->where('request_id', $request->id)
            ->where('version', $request->version)
            ->orderBy('owner')
            ->get();

        foreach ($commands as $command) {
            if ($command->owner === LifecycleOwners::LOCAL || in_array($command->status, LifecycleOwners::TERMINAL, true)) {
                continue;
            }
            if (($command->checkpoint['phase'] ?? null) === 'operator_needed') {
                continue;
            }

            // Perform remote network dispatch OUTSIDE any SQL transaction!
            $dispatchResult = $this->authority->dispatchRemoteOwnerCommand(
                owner: $command->owner,
                commandId: $command->id,
                subjectUserId: $request->subject_user_id,
                version: $request->version,
                scope: $request->scope ?? [],
            );

            $outcome = $dispatchResult['outcome'] ?? 'failed';
            DB::transaction(static function () use ($command, $outcome, $maxAttempts): void {
                /** @var LifecycleCommand $locked */
                $locked = LifecycleCommand::query()->whereKey($command->id)->lockForUpdate()->firstOrFail();
                if (in_array($locked->status, LifecycleOwners::TERMINAL, true)) {
                    return;
                }
                $nextAttempts = $locked->attempts + 1;
                if ($outcome !== 'accepted' && $nextAttempts >= $maxAttempts) {
                    $locked->forceFill([
                        'status' => 'blocked',
                        'attempts' => $nextAttempts,
                        'checkpoint' => ['phase' => 'operator_needed', 'attempt' => $nextAttempts],
                    ])->save();
                } else {
                    $locked->forceFill([
                        'status' => 'dispatched',
                        'attempts' => $nextAttempts,
                        'dispatched_at' => $locked->dispatched_at ?? now(),
                        'checkpoint' => ['phase' => 'dispatched', 'attempt' => $nextAttempts],
                    ])->save();
                }
            });
        }

        return $this->evaluateHonestCompletion($request->refresh());
    }

    /**
     * Evaluate honest completion without claiming global erasure when content or another required contour is unpinned or held (S04).
     *
     * @return array{
     *     request_id: string,
     *     version: int,
     *     state: string,
     *     completion_status: 'completed_for_pinned_scope'|'blocked_or_pending'|'incomplete_unpinned_contours',
     *     unpinned_contours: list<string>,
     *     held_or_blocked_owners: list<string>,
     *     operator_needed_owners: list<string>,
     *     retained_exceptions: list<string>
     * }
     */
    public function evaluateHonestCompletion(ErasureRequest $request): array
    {
        $commands = LifecycleCommand::query()
            ->where('request_id', $request->id)
            ->where('version', $request->version)
            ->orderBy('owner')
            ->get();

        $pinnedOwners = $request->required_owners ?? LifecycleOwners::PINNED;
        $requestedContours = $request->scope['required_contours'] ?? LifecycleOwners::PINNED;
        $unpinned = array_values(array_diff($requestedContours, $pinnedOwners));

        $heldOrBlocked = [];
        $operatorNeeded = [];
        $retainedExceptions = [];
        $allPinnedTerminal = true;

        foreach ($commands as $cmd) {
            if (($cmd->checkpoint['phase'] ?? null) === 'operator_needed') {
                $operatorNeeded[] = $cmd->owner;
                $allPinnedTerminal = false;
            } elseif (in_array($cmd->status, ['held', 'blocked', 'uncertain'], true)) {
                $heldOrBlocked[] = $cmd->owner;
                $allPinnedTerminal = false;
            } elseif (! in_array($cmd->status, LifecycleOwners::TERMINAL, true)) {
                $allPinnedTerminal = false;
            } elseif ($cmd->disposition === 'retained') {
                $retainedExceptions[] = $cmd->owner;
            }
        }

        if ($heldOrBlocked !== [] || $operatorNeeded !== []) {
            $request->forceFill(['status' => ErasureStatus::Blocked])->save();
        }

        $completionStatus = match (true) {
            ! $allPinnedTerminal => 'blocked_or_pending',
            $unpinned !== [] => 'incomplete_unpinned_contours',
            default => 'completed_for_pinned_scope',
        };

        return [
            'request_id' => $request->id,
            'version' => $request->version,
            'state' => $request->status->value,
            'completion_status' => $completionStatus,
            'unpinned_contours' => $unpinned,
            'held_or_blocked_owners' => $heldOrBlocked,
            'operator_needed_owners' => $operatorNeeded,
            'retained_exceptions' => $retainedExceptions,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function canonicalize(array $data): array
    {
        ksort($data);
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = $this->canonicalize($v);
            }
        }

        return $data;
    }
}
