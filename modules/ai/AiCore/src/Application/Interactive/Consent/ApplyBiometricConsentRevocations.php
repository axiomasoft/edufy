<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/** Bounded execution of the existing carrier intent protocol; unresolved work remains visible to the operator. */
final readonly class ApplyBiometricConsentRevocations
{
    public function __construct(private InteractiveConsentGate $gate, private TenantContext $tenant) {}

    /** @return array{applied: int, unresolved: int} */
    public function execute(): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Consent owner reads run after delivery commit, outside SQL locks.');
        }
        $applied = 0;
        $rows = DB::table('carrier_intents')->where('kind', RecordBiometricConsentRevocation::KIND)->where('state', 'pending')
            ->orderBy('created_at')->orderBy('id')->limit(20)->get();
        foreach ($rows as $row) {
            $claim = DB::table('carrier_intents')->where('id', $row->id)->where('state', 'pending')->update(['state' => 'submitting']);
            if ($claim !== 1) {
                continue;
            }
            try {
                $this->tenant->runFor(TenantKey::platform(), fn () => $this->gate->enforceActive($row->idempotency_key));
                DB::table('carrier_intents')->where('id', $row->id)->where('state', 'submitting')->update(['state' => 'confirmed']);
                $applied++;
            } catch (Throwable $error) {
                // As in IntentWorker: one automatic attempt; a crash/submission failure is durable operator work.
                DB::table('carrier_intents')->where('id', $row->id)->where('state', 'submitting')->update(['state' => 'uncertain']);
                Log::warning('ai.biometric_consent.unresolved', ['event_id' => $row->event_id, 'exception' => $error::class]);
            }
        }
        $unresolved = DB::table('carrier_intents')->where('kind', RecordBiometricConsentRevocation::KIND)
            ->whereIn('state', ['submitting', 'uncertain', 'failed'])->count();

        return ['applied' => $applied, 'unresolved' => $unresolved];
    }
}
