<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Contracts\ProfileWriteAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Deadline;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/** A current observation for sending personal data, distinct from later result-write permission. */
final readonly class RunDataAdmission
{
    public function __construct(private ConsentService $consents, private ErasureReviewSource $erasure,
        private ProfileWriteAdmission $profiles, private TenantContext $tenant) {}

    public function observe(string $schoolId, ?string $studentId, string $agentCode): ?string
    {
        if ($studentId === null) {
            return null;
        }
        $this->outsideLocalTransaction() || throw new LogicException('Provider data admission must observe owners outside a transaction.');
        TenantKey::assertColumn($this->tenant, $schoolId);
        $observations = RunRequestObservations::current();
        $loadConsent = fn () => $this->consents->current($studentId, 'personal_data', ConsentScope::School, $schoolId);
        $consent = $observations === null ? $loadConsent() : $observations->rememberConsent($schoolId, $studentId, 'personal_data', $loadConsent);
        $schoolErasures = fn (): array => $this->erasure->requests($studentId);
        $platformErasures = fn (): array => $this->tenant->runFor(TenantKey::platform(), $schoolErasures);
        if ($consent === null || ! $consent->granted || $consent->studentId !== $studentId || $consent->schoolId !== $schoolId || $consent->type !== 'personal_data'
            || ($observations?->rememberErasures("school:{$schoolId}", $studentId, $schoolErasures) ?? $schoolErasures()) !== []
            || ($observations?->rememberErasures('platform:platform', $studentId, $platformErasures) ?? $platformErasures()) !== []) {
            throw ValidationException::withMessages(['consent' => ['Current consent and absence of erasure are required before provider processing.']]);
        }
        if (in_array($agentCode, ['lesson_summary', 'recommendations'], true)) {
            $observations?->requireBudget(Deadline::MIN_CALL_BUDGET_MS, 'profile.write_admission');
            $this->profiles->assertProfileUpdatesAllowed($studentId, $schoolId);
        }

        return 'personal_data:'.$consent->id.':'.hash('sha256', json_encode([
            $consent->studentId, $consent->schoolId, $consent->policyVersion, $consent->grantedAt,
        ], JSON_THROW_ON_ERROR));
    }

    /** Harness wrapper level lives in edufy.wire.transaction_baseline; without that binding the threshold stays 0. */
    private function outsideLocalTransaction(): bool
    {
        $threshold = 0;
        if (app()->bound('edufy.wire.transaction_baseline')) {
            $baseline = app('edufy.wire.transaction_baseline');
            $connection = DB::getDefaultConnection();
            if (is_array($baseline) && is_int($baseline[$connection] ?? null)) {
                $threshold = $baseline[$connection];
            }
        }

        return DB::transactionLevel() === $threshold;
    }
}
