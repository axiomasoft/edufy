<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Models\AiRunIntent;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Step 1 of a paid run — the intent is committed in the ai schema before commerce is asked for anything, so a
 * crash after this point leaves a durable row to reserve or reconcile, never an untracked commerce reservation.
 */
final readonly class RecordRunIntent
{
    public function __construct(private TenantContext $tenant) {}

    public function execute(string $schoolId, string $agentCode, string $accountRef, int $amountMinor, ?string $consentRef = null, ?string $dataRef = null, ?string $operationId = null): AiRunIntent
    {
        DB::transactionLevel() === 0 || throw new LogicException('Run intent must commit outside a caller transaction before Commerce IO.');
        $amountMinor > 0 || throw new InvalidArgumentException('Run intent amount must be positive.');
        TenantKey::assertColumn($this->tenant, $schoolId);

        $operationId === null || Str::isUuid($operationId) || throw new InvalidArgumentException('Run operation must be a UUID.');
        $attributes = [
            'school_id' => $schoolId,
            'agent_code' => $agentCode,
            'account_ref' => $accountRef,
            'amount_minor' => $amountMinor,
            'consent_ref' => $consentRef,
            'data_ref' => $dataRef,
            'state' => AiRunIntent::PENDING,
        ];
        if ($operationId === null) {
            return AiRunIntent::query()->create(['operation_id' => (string) Str::uuid7()] + $attributes);
        }
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->firstOrCreate(['operation_id' => $operationId], $attributes);
        foreach (['school_id', 'agent_code', 'account_ref', 'amount_minor', 'consent_ref', 'data_ref'] as $field) {
            $intent->{$field} === $attributes[$field] || throw new LogicException('Run operation was reused with a different admission body.');
        }

        return $intent;
    }
}
