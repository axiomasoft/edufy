<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\AccountRetentionClock;
use Platform\Domain\Models\ErasureRequest;
use Platform\Domain\Models\LifecycleCommand;

/** Reads the identity acknowledgement stored on this service. No identity table is selected. */
final class LocalAccountRetentionClock implements AccountRetentionClock
{
    public function deletedAt(string $accountId): ?CarbonImmutable
    {
        $rows = DB::table('lifecycle_subject_evidence')->where('subject_id', $accountId)->where('disposition', 'deleted')->orderByDesc('deleted_at')->get();
        foreach ($rows as $row) {
            if ($row->deleted_at === null) {
                continue;
            }
            $command = LifecycleCommand::query()->find($row->command_id);
            if ($command === null || $command->version !== (int) $row->version) {
                continue;
            }
            $request = ErasureRequest::query()->find($command->request_id);
            if ($request === null || $request->version !== (int) $row->version) {
                continue;
            }

            return CarbonImmutable::parse($row->deleted_at);
        }

        return null;
    }
}
