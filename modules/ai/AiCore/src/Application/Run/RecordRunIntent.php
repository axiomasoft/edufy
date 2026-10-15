<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Models\AiRunIntent;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * C4.2 U1: step 1 of a paid run — the intent is committed in the ai schema before commerce is asked for anything, so a
 * crash after this point leaves a durable row to reserve or reconcile, never an untracked commerce reservation.
 */
final readonly class RecordRunIntent
{
    public function __construct(private TenantContext $tenant) {}

    public function execute(string $schoolId, string $agentCode, string $accountRef, int $amountMinor, ?string $consentRef = null, ?string $dataRef = null): AiRunIntent
    {
        $amountMinor > 0 || throw new InvalidArgumentException('Run intent amount must be positive.');
        TenantKey::assertColumn($this->tenant, $schoolId);

        return AiRunIntent::query()->create([
            'operation_id' => (string) Str::uuid7(),
            'school_id' => $schoolId,
            'agent_code' => $agentCode,
            'account_ref' => $accountRef,
            'amount_minor' => $amountMinor,
            'consent_ref' => $consentRef,
            'data_ref' => $dataRef,
            'state' => AiRunIntent::PENDING,
        ]);
    }
}
