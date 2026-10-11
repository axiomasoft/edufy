<?php

declare(strict_types=1);

namespace Identity\Application\Consents;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\ConsentHistory;
use Identity\Contracts\ConsentRecord;
use Identity\Domain\Models\Consent;
use Illuminate\Support\Facades\DB;

final readonly class ConsentHistoryReader implements ConsentHistory
{
    public function __construct(private TenantContext $tenant) {}

    public function revocations(string $studentId, string $type, ?string $schoolId): array
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        $records = [];
        $previousGranted = true;
        foreach (Consent::query()->where('student_id', $studentId)->where('type', $type)
            ->where('school_id', $schoolId)->whereNull('scope_type')
            ->orderBy('granted_at')->orderBy('id')->get() as $consent) {
            if (! $consent->granted && $previousGranted) {
                $records[] = new ConsentRecord(id: $consent->id, actorId: $consent->parent_id,
                    studentId: $studentId, type: $type, schoolId: $schoolId,
                    policyVersion: $consent->policy_version, granted: false,
                    grantedAt: $consent->granted_at->toAtomString());
            }
            $previousGranted = $consent->granted;
        }

        return $records;
    }

    public function synchronized(string $studentId, callable $operation): mixed
    {
        return DB::transaction(function () use ($studentId, $operation): mixed {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['consent:'.$studentId]);

            return $operation();
        });
    }
}
