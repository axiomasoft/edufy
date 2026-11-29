<?php

declare(strict_types=1);

namespace Moderation\Application\Boundary;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Moderation\Domain\Models\WireAdmission;

/** Admission holds no lock during owner IO and never reassigns an ambiguous operation to another request. */
final class CommandAdmission
{
    public function admit(OperationRequest $request, string $hash, string $binding): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Command preparation requires no caller transaction.');
        }
        DB::transaction(function () use ($request, $hash, $binding): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 6051))', [
                hash('sha256', "moderation\0".$request->caller->service."\0".$request->operationId),
            ]);
            $table = (new WireAdmission)->getTable();
            $existing = DB::table($table)->where('caller_service', $request->caller->service)->where('operation_id', $request->operationId)->first();
            if ($existing !== null) {
                if (! ($request->fingerprint?->matchesStored($existing->input_hash) ?? hash_equals($existing->input_hash, $hash))) {
                    throw new WireException(ErrorCode::IdempotencyConflict);
                }
                if (! hash_equals($existing->authorization_binding, $binding)) {
                    throw new WireException(ErrorCode::Forbidden);
                }

                return;
            }
            DB::table($table)->insert(['caller_service' => $request->caller->service, 'operation_id' => $request->operationId,
                'input_hash' => $hash, 'authorization_binding' => $binding, 'created_at' => now('UTC')]);
        });
    }
}
