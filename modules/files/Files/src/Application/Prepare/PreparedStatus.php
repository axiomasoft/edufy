<?php

declare(strict_types=1);

namespace Files\Application\Prepare;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\InputFingerprint;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Domain\Models\PreparedAttachment;
use Files\Domain\Models\WireCommand;
use Illuminate\Support\Facades\DB;

/** Authorized observation, serialized with the existing prepare execution fence. Never prepares or consumes. */
final readonly class PreparedStatus
{
    public function __construct(private CanonicalActor $actors, private ObjectPermission $permission) {}

    public function query(OperationRequest $request): HandlerResult
    {
        if (DB::transactionLevel() !== 0) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $scope = $request->scope;
        $p = $request->payload;
        if ($request->caller->service !== 'government' || $scope['type'] !== 'ministry' || $scope['owner'] !== 'files'
            || $scope['id'] === null || $scope['purpose'] !== 'attachments.prepare'
            || $p['target_type'] !== 'ministry_staff_verification' || $p['prepared_operation_id'] !== strtolower($p['prepared_operation_id'])) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $account = $this->actors->accountId($request->actorCredential);
        if ($account === null || ! $this->permission->allows('government', $p['target_type'], $p['target_id'],
            $account, $scope['id'], 'attachments.prepare', null)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return DB::transaction(function () use ($p, $account, $scope): HandlerResult {
            // Identical to PostgresIdempotencyRegistry(files, government, P); do not substitute a receipt-row mutex.
            $locked = DB::selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6051)) AS locked',
                [hash('sha256', "files\0government\0".$p['prepared_operation_id'])])->locked;
            $result = ['prepared_operation_id' => $p['prepared_operation_id'], 'state' => 'in_progress',
                'prepare_input_hash' => null, 'expires_at' => null];
            if (! $locked) {
                return new HandlerResult(['result' => $result]);
            }
            $command = WireCommand::query()->where('caller_service', 'government')->where('operation_id', $p['prepared_operation_id'])->first();
            $receipt = PreparedAttachment::query()->where('caller_service', 'government')->where('operation_id', $p['prepared_operation_id'])->first();
            if ($receipt === null && $command === null) {
                $result['state'] = 'absent';

                return new HandlerResult(['result' => $result]);
            }
            if (($command !== null && $command->authorization_binding !== 'actor:'.$account)
                || ($receipt !== null && ($receipt->actor_account_id !== $account
                    || $receipt->object_type !== $p['target_type'] || $receipt->object_id !== $p['target_id']
                    || $receipt->scope_type !== $scope['type'] || $receipt->scope_id !== $scope['id'] || $receipt->purpose !== $scope['purpose']))) {
                throw new WireException(ErrorCode::Forbidden);
            }
            // A failed command alone has no retained object binding to authorize disclosure.
            if ($receipt === null) {
                throw new WireException(ErrorCode::Forbidden);
            }
            // A historic bound receipt without its command is not generic authoritative absence.
            if ($command === null || (int) $command->http_status !== 200) {
                throw new WireException(ErrorCode::Conflict);
            }
            $result['state'] = $receipt->consumed_at !== null ? 'consumed' : ($receipt->expires_at->isPast() ? 'expired' : 'prepared');
            $result['prepare_input_hash'] = $receipt->status_input_hash ?? $this->historicStatusHash($command->input_hash);
            $result['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', $receipt->expires_at->getTimestamp());

            return new HandlerResult(['result' => $result]);
        });
    }

    private function historicStatusHash(string $stored): string
    {
        // N-1 stored the public digest itself. Early JCS writes for this specific v1 ministry
        // request have the same digest bytes: fixed ASCII keys and labels, UUIDs, lists and integer revisions.
        return str_starts_with($stored, InputFingerprint::JCS_V1_PREFIX) ? substr($stored, strlen(InputFingerprint::JCS_V1_PREFIX)) : $stored;
    }
}
