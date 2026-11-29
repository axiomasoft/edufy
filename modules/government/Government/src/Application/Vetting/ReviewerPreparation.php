<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\InputFingerprint;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\WireException;
use Government\Application\Ports\Files\PreparedAttachments;
use Government\Application\Ports\Moderation\CurrentPrescreen;
use Government\Domain\Fsm\Guards\MinistryVettingGuard;
use Government\Domain\Fsm\Policies\MinistryVettingPolicy;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Domain\Models\VettingApprovalIntent;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** Immutable preparation outside locks, followed by current-facts local approval. */
final readonly class ReviewerPreparation
{
    public function __construct(private ReviewerAdmission $admission, private PreparedAttachments $files,
        private MinistryVettingGuard $guard, private MinistryVettingPolicy $policy, private CurrentPrescreen $prescreen) {}

    public static function fence(string $operation, bool $try = false): bool
    {
        $key = hash('sha256', "government\0identity\0".strtolower($operation));
        if ($try) {
            return DB::selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6051)) AS locked', [$key])->locked;
        }
        PostgresIdempotencyRegistry::acquireCommandLock(static fn (string $sql, array $bindings): array => DB::select($sql, $bindings), $key);

        return true;
    }

    public static function bounded(callable $operation): mixed
    {
        return DB::transaction(function () use ($operation): mixed {
            DB::statement("SET LOCAL lock_timeout = '200ms'");

            return $operation();
        });
    }

    public function prepare(OperationRequest $request, #[SensitiveParameter] ReviewerActorContext $context, array $initial, string $hash): array
    {
        VettingOwnerReads::outsideTransaction();
        $this->currentPrescreen($initial);
        [$intent, $created] = self::bounded(function () use ($request, $initial, $hash): array {
            self::fence($request->operationId);
            $this->admission->fresh($initial);
            $existing = $this->find($request->operationId);
            if ($existing !== null) {
                $this->assertReplayIntent($existing, $request, $initial, $hash);

                return [$existing, false];
            }
            $v = MinistryStaffVerification::query()->lockForUpdate()->find($initial['snapshot']['id']);
            $this->admission->fresh($initial);
            if ($v === null || ! $this->same($initial['snapshot'], ReviewerAdmission::snapshot($v))) {
                throw new WireException(ErrorCode::StaleRevision);
            }
            $snapshot = $initial['snapshot'];
            $versions = [$snapshot['basis_file_id']];
            $intent = VettingApprovalIntent::query()->create([
                'caller_service' => 'identity', 'operation_id' => $request->operationId,
                'actor_account_id' => $initial['actor']['account_id'], 'verification_id' => $v->id, 'ministry_id' => $v->ministry_id,
                'basis_revision' => $v->basis_revision, 'snapshot' => $snapshot, 'approval' => $request->payload,
                'file_version_ids' => $versions, 'input_hash' => InputFingerprint::actorHash($initial['actor']['account_id'], $hash),
                'prepared_operation_id' => CallContext::uuid(),
                'prepare_input_hash' => PreparedAttachmentInput::hash($versions, $v->id, $v->ministry_id, $v->basis_revision),
                'state' => 'prepare_unknown', 'retain_until' => now()->addDays(30),
            ]);

            return [$intent, true];
        });
        if ($intent->state === 'approved') {
            // A retained local terminal result does not use the in_review-only Files callback.
            return $this->refresh($request, $context, $initial, $intent);
        }
        // A durable prepared reply already has P and expiry; K2 verifies the receipt in the final transaction.
        // A crash/lost reply has only prepare_unknown custody and still requires status-first reconciliation.
        if (! $created && $intent->state === 'prepared') {
            if ($intent->expires_at === null || $intent->expires_at->getTimestamp() <= time()) {
                throw new WireException(ErrorCode::Conflict);
            }
            $state = 'prepared';
        } elseif (! $created) {
            $state = $this->remoteState($intent, $this->files->status($intent, $context, $request->correlationId));
            if ($state === 'prepare_unknown') {
                throw new WireException(ErrorCode::Unavailable);
            }
            if (in_array($state, ['conflict', 'expired'], true)) {
                throw new WireException(ErrorCode::Conflict);
            }
        } else {
            $state = 'absent';
        }
        if ($state === 'absent') {
            $reply = $this->files->prepare($intent, $context, $request->correlationId);
            if ($reply['prepared_operation_id'] !== $intent->prepared_operation_id) {
                throw new WireException(ErrorCode::Conflict);
            }
            $expiry = $reply['expires_at'];
            $state = strtotime($expiry) > time() ? 'prepared' : 'expired';
        } else {
            $expiry = $intent->expires_at?->format('Y-m-d\TH:i:s\Z');
        }
        // Remote receipt custody survives a later local effect rollback.
        self::bounded(function () use ($intent, $state, $expiry): void {
            self::fence($intent->operation_id);
            $locked = $this->find($intent->operation_id, true);
            if ($locked->expires_at !== null && $locked->expires_at->format('Y-m-d\TH:i:s\Z') !== $expiry) {
                throw new WireException(ErrorCode::Conflict);
            }
            if ($locked->state === 'approved') {
                return;
            }
            if (in_array($locked->state, ['conflict', 'expired'], true)) {
                throw new WireException(ErrorCode::Conflict);
            }
            $locked->forceFill(['state' => $state, 'expires_at' => $expiry])->save();
        });
        if ($state !== 'prepared') {
            throw new WireException(ErrorCode::Conflict);
        }
        $intent->expires_at = $expiry;

        return $this->refresh($request, $context, $initial, $intent);
    }

    public function observeReplay(OperationRequest $request, #[SensitiveParameter] ReviewerActorContext $context, array $initial, string $hash): array
    {
        VettingOwnerReads::outsideTransaction();
        $intent = $this->find($request->operationId) ?? throw new WireException(ErrorCode::NotFound);
        $this->assertReplayIntent($intent, $request, $initial, $hash);

        return $this->refresh($request, $context, $initial, $intent);
    }

    private function assertReplayIntent(VettingApprovalIntent $intent, OperationRequest $request, array $initial, string $hash): void
    {
        $this->binding($intent, $request, $initial);
        $accountId = $initial['actor']['account_id'];
        $matches = $request->fingerprint?->forActor($accountId)->matchesStored($intent->input_hash)
            ?? hash_equals($intent->input_hash, InputFingerprint::actorHash($accountId, $hash));
        if (! $matches) {
            throw new WireException(ErrorCode::IdempotencyConflict);
        }
        if (! ReviewerAdmission::matchesSnapshot($intent->snapshot, $initial['snapshot'], $intent->state === 'approved')) {
            throw new WireException(ErrorCode::StaleRevision);
        }
    }

    public function revalidate(OperationRequest $request, array $final): string
    {
        $this->admission->fresh($final);
        $intent = $this->find($request->operationId, true);
        $this->admission->fresh($final);
        $v = MinistryStaffVerification::query()->lockForUpdate()->find($request->payload['verification_id']);
        $this->admission->fresh($final);
        if ($intent === null || $v === null || ! $this->same($final['snapshot'], ReviewerAdmission::snapshot($v))
            || ! ReviewerAdmission::matchesSnapshot($intent->snapshot, ReviewerAdmission::snapshot($v), $intent->state === 'approved')
            || ! in_array($intent->state, ['prepared', 'approved'], true)
            || ($intent->state !== 'approved' && ($intent->expires_at === null || $intent->expires_at->getTimestamp() <= time()))) {
            throw new WireException(ErrorCode::StaleRevision);
        }
        $this->binding($intent, $request, $final);
        if ($intent->basis_revision !== $request->expectedRevision || $intent->file_version_ids !== [$v->basis_file_id]
            || ! $this->same($intent->approval, $request->payload)
            || $intent->prepare_input_hash !== PreparedAttachmentInput::hash($intent->file_version_ids, $v->id, $v->ministry_id, $v->basis_revision)
            || ! $this->policy->reviewer($final['actor']['account_id'], $v->attributesToArray())) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($intent->state !== 'approved') {
            $this->approvalGuard($v->attributesToArray(), $intent->approval);
        }

        return 'actor:'.$final['actor']['account_id'];
    }

    public function approve(OperationRequest $request, array $final): HandlerResult
    {
        // Called only after registry + intent + verification locks and revalidation.
        $intent = $this->find($request->operationId, true);
        $this->admission->fresh($final);
        if ($intent === null || $intent->state !== 'prepared') {
            throw new WireException(ErrorCode::Conflict);
        }
        app(MinistryVettingProcessHandler::class)->approvePrepared($intent->verification_id,
            [...$intent->approval, 'prepared_operation_id' => $intent->prepared_operation_id, 'expected_revision' => $intent->basis_revision],
            $final['actor']['account_id'], $final['snapshot']);
        $intent->forceFill(['state' => 'approved'])->save();
        $this->admission->fresh($final);

        return new HandlerResult(['result' => ['verification_id' => $intent->verification_id, 'status' => 'approved']], revision: $intent->basis_revision);
    }

    public function status(OperationRequest $request, #[SensitiveParameter] ReviewerActorContext $context): HandlerResult
    {
        $initial = $this->admission->observe($request, $context);
        $s = strtolower($request->payload['approval_operation_id']);
        $intent = $this->find($s);
        $state = 'absent';
        if ($intent !== null) {
            $this->binding($intent, $request, $initial);
            $state = ! ReviewerAdmission::matchesSnapshot($intent->snapshot, $initial['snapshot'], $intent->state === 'approved') ? 'conflict'
                : ($intent->state === 'approved' ? 'approved' : $this->remoteState($intent, $this->files->status($intent, $context, $request->correlationId)));
        }
        $final = $this->refresh($request, $context, $initial);

        return self::bounded(function () use ($request, $s, $intent, $state, $final): HandlerResult {
            if (! self::fence($s, true)) {
                $state = 'prepare_unknown';
            } else {
                $this->admission->fresh($final);
                $current = $this->find($s, true);
                $this->admission->fresh($final);
                $v = MinistryStaffVerification::query()->lockForUpdate()->find($request->payload['verification_id']);
                $this->admission->fresh($final);
                if ($v === null || ! $this->same($final['snapshot'], ReviewerAdmission::snapshot($v))) {
                    throw new WireException(ErrorCode::StaleRevision);
                }
                // Another invocation may have admitted/advanced its checkpoint during the remote observation.
                if (($current === null) !== ($intent === null)) {
                    $state = 'prepare_unknown';
                } elseif ($current !== null) {
                    $this->binding($current, $request, $final);
                    if (! ReviewerAdmission::matchesSnapshot($current->snapshot, $final['snapshot'], $current->state === 'approved')) {
                        $state = 'conflict';
                    } elseif ($current->state === 'approved') {
                        $state = 'approved';
                    } elseif ($state === 'absent') {
                        // Local durable admission survives an authoritative remote absence.
                        $state = 'prepare_unknown';
                    }
                }
            }
            $this->admission->fresh($final);

            return new HandlerResult(['result' => ['approval_operation_id' => $s, 'state' => $state]], revision: $final['snapshot']['basis_revision']);
        });
    }

    private function remoteState(VettingApprovalIntent $intent, array $reply): string
    {
        if ($reply['prepared_operation_id'] !== $intent->prepared_operation_id) {
            throw new WireException(ErrorCode::Conflict);
        }
        if (in_array($reply['state'], ['absent', 'in_progress'], true)) {
            return $reply['state'] === 'in_progress' ? 'prepare_unknown' : 'absent';
        }
        if ($reply['prepare_input_hash'] !== $intent->prepare_input_hash || $reply['expires_at'] === null
            || ($intent->expires_at !== null && $intent->expires_at->format('Y-m-d\TH:i:s\Z') !== $reply['expires_at'])) {
            return 'conflict';
        }
        $intent->expires_at = $reply['expires_at'];

        return $reply['state'] === 'consumed' ? 'conflict' : ($reply['state'] === 'expired' || strtotime($reply['expires_at']) <= time() ? 'expired' : 'prepared');
    }

    private function refresh(OperationRequest $request, #[SensitiveParameter] ReviewerActorContext $context, array $initial, ?VettingApprovalIntent $intent = null): array
    {
        $final = $this->admission->observe($request, $context);
        if ($initial['actor']['account_id'] !== $final['actor']['account_id']
            || $initial['actor']['principal_revision'] !== $final['actor']['principal_revision']) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if (! $this->same($initial['snapshot'], $final['snapshot']) || ($intent !== null && ! ReviewerAdmission::matchesSnapshot($intent->snapshot, $final['snapshot'], $intent->state === 'approved'))) {
            throw new WireException(ErrorCode::StaleRevision);
        }
        if ($request->operation->isCommand() && $final['snapshot']['status'] !== 'approved') {
            $this->approvalGuard($final['snapshot'], $request->payload);
            $final['prepared_expires_at'] = $intent?->expires_at?->getTimestamp();
        }
        $this->currentPrescreen($final);
        $this->admission->fresh($final);

        return $final;
    }

    private function currentPrescreen(array $observation): void
    {
        // Retained approved results are historical receipts, admitted by current reviewer authority.
        if ($observation['snapshot']['status'] !== 'approved'
            && $this->prescreen->current($observation['snapshot'])['verdict'] !== 'allow') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->admission->fresh($observation);
    }

    private function approvalGuard(array $snapshot, array $payload): void
    {
        if (! $this->guard->approval($snapshot, $payload)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->guard->expiry($snapshot['requested_until']);
    }

    private function binding(VettingApprovalIntent $intent, OperationRequest $request, array $observation): void
    {
        if ($intent->actor_account_id !== $observation['actor']['account_id'] || $intent->verification_id !== $request->payload['verification_id']
            || $intent->ministry_id !== $request->scope['id']) {
            throw new WireException(ErrorCode::Forbidden);
        }
    }

    private function find(string $s, bool $lock = false): ?VettingApprovalIntent
    {
        $query = VettingApprovalIntent::query()->where('caller_service', 'identity')->where('operation_id', $s);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function same(array $a, array $b): bool
    {
        ksort($a);
        ksort($b);

        return $a === $b;
    }
}
