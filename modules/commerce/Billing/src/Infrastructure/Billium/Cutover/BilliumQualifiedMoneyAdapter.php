<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Cutover;

use Billing\Contracts\Cutover\BilliumCutoverDecision;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Contracts\Cutover\ExternalMoneyReconciliationReceipt;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Database\RlsSessionContext;
use Billium\Execution\Contracts\ExecutionReadiness;
use Billium\Rating\Contracts\PriceVersionStore;
use Billium\Rating\Enums\StrategyId;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class UnsupportedMonetaryCurrencyException extends InvalidArgumentException {}

final readonly class BilliumQualifiedMoneyAdapter implements BilliumCutoverQualificationPort
{
    public function __construct(
        private CallerContext $callers,
        private CreditUnitCapabilityCheck $units,
        private PriceVersionStore $prices,
        private ExecutionReadiness $execution,
    ) {}

    public function qualifyAdapterParityAndUnits(
        string $accountId, string $reservationId, string $usageEventId, int $amountMinor,
        string $currency, int $precisionScale, int $backfillSeq, bool $cutoverAdmitted = false,
    ): BilliumCutoverDecision {
        if ($currency !== 'RUB') {
            throw new UnsupportedMonetaryCurrencyException('billium_cutover_requires_rub');
        }
        if ($precisionScale !== 2 || $amountMinor <= 0 || $backfillSeq < 1
            || trim($accountId) === '' || trim($reservationId) === '' || trim($usageEventId) === '') {
            throw new InvalidArgumentException('invalid_monetary_qualification');
        }
        EdufyDispatchEgress::assertTx0();
        $caller = $this->callers->current();
        $request = compact('accountId', 'reservationId', 'usageEventId', 'amountMinor', 'currency', 'precisionScale', 'backfillSeq', 'cutoverAdmitted');
        $digest = $this->scopedDigest($caller, $request);
        $db = DB::connection(config('billium.connection'));
        $replay = $this->qualifyUnderLock($db, $caller, $request, $digest, ready: false);
        if ($replay !== null) {
            return $replay;
        }
        // Both the price reader's caller lookup and ExecutionReadiness require Tx0.
        try {
            $this->assertCatalogAndExecutionReady();
        } catch (\Throwable $failure) {
            // A competing call could have committed the same request while readiness was changing.
            return $this->qualifyUnderLock($db, $caller, $request, $digest, ready: false) ?? throw $failure;
        }

        return $this->qualifyUnderLock($db, $caller, $request, $digest, ready: true);
    }

    private function qualifyUnderLock(Connection $db, Caller $caller, array $request, string $digest, bool $ready): ?BilliumCutoverDecision
    {
        return $this->transactWithAccountHeadLock($db, $request['accountId'], function (int $head) use ($db, $caller, $request, $digest, $ready) {
            $key = ['account_id' => $request['accountId'], 'backfill_seq' => $request['backfillSeq']];
            $journal = $db->table('commerce.bil_monetary_qualifications');
            $stored = (clone $journal)->where($key)->first();
            if ($stored !== null) {
                return new BilliumCutoverDecision(...$this->replay($digest, $stored->request_digest, $stored->decision_payload));
            }
            if ($request['backfillSeq'] <= $head) {
                throw new InvalidArgumentException('backfill_seq_regression');
            }
            if (! $ready) {
                return null;
            }
            RlsSessionContext::apply($db, $caller);
            $caps = $this->units->capabilities($db, $caller);
            $modules = ['platform', 'ledger', 'usage', 'rating', 'schedule', 'documents', 'collection', 'execution'];
            if ($caps->specRevision !== config('edufy-billing-host.expected_spec_revision') || $caps->catalogs === []
                || array_diff($modules, array_column($caps->enabledModules, 'module')) !== []) {
                throw new RuntimeException('billium_capabilities_unavailable');
            }
            $this->units->verifyCreditUnitScale4($caps);
            $decision = new BilliumCutoverDecision(...($request + [
                'qualified' => true, 'status' => 'qualified', 'writerCustodyOwner' => 'edufy.billing', 'witnessKind' => $caps->digest,
            ]));
            $journal->insert($key + ['reservation_id' => $request['reservationId'], 'usage_event_id' => $request['usageEventId'],
                'request_digest' => $digest, 'decision_payload' => json_encode($decision, JSON_THROW_ON_ERROR)]);
            $db->table('commerce.bil_monetary_qualification_heads')->where('account_id', $request['accountId'])
                ->update(['last_backfill_seq' => $request['backfillSeq'], 'updated_at' => $db->raw('now()')]);

            return $decision;
        });
    }

    private function assertCatalogAndExecutionReady(): void
    {
        $price = $this->prices->find('ai_credits_overage', 1);
        if ($price === null || $price->currency !== 'RUB' || $price->currencyExponent !== 2 || $price->unit !== 'credit'
            || $price->strategyId !== StrategyId::PerUnit || $price->strategyVersion !== 2
            || $price->quantityRules->conversionNumerator !== '1' || $price->quantityRules->conversionDenominator !== '10000') {
            throw new RuntimeException('billium_credit_price_unavailable');
        }
        if (config('billium.execution.outgoing_enabled') !== true) {
            throw new RuntimeException('billium_execution_outgoing_disabled');
        }
        $this->execution->assertConfigured(config('billium.execution.release_evidence_ref'), config('billium.execution.retention_policy_ref'));
    }

    private function transactWithAccountHeadLock(Connection $db, string $accountId, Closure $operation): mixed
    {
        return $db->transaction(static function () use ($db, $accountId, $operation) {
            $heads = $db->table('commerce.bil_monetary_qualification_heads');
            $heads->insertOrIgnore(['account_id' => $accountId, 'last_backfill_seq' => 0, 'updated_at' => $db->raw('now()')]);

            return $operation((int) $heads->where('account_id', $accountId)->lockForUpdate()->value('last_backfill_seq'));
        });
    }

    public function reconcileExternalMoneyOutcome(
        string $accountId, string $reservationId, string $operationId, string $providerOutcome,
        int $amountMinor, bool $cutoverAdmitted = false,
    ): ExternalMoneyReconciliationReceipt {
        if ($amountMinor <= 0 || trim($accountId) === '' || trim($reservationId) === '' || trim($operationId) === '') {
            throw new InvalidArgumentException('invalid_external_money_input');
        }
        EdufyDispatchEgress::assertTx0();
        $caller = $this->callers->current();
        $db = DB::connection(config('billium.connection'));
        $key = ['account_id' => $accountId, 'reservation_id' => $reservationId, 'operation_id' => $operationId];
        $digest = $this->scopedDigest($caller, [$key, $providerOutcome, $amountMinor, $cutoverAdmitted]);

        return $this->transactWithAccountHeadLock($db, $accountId, function () use (
            $db, $key, $digest, $caller, $accountId, $reservationId, $operationId, $providerOutcome, $amountMinor, $cutoverAdmitted,
        ) {
            $journal = $db->table('commerce.bil_external_money_reconciliations');
            $stored = (clone $journal)->where($key)->first();
            if ($stored !== null) {
                return new ExternalMoneyReconciliationReceipt(...$this->replay($digest, $stored->input_digest, $stored->receipt_payload));
            }
            RlsSessionContext::apply($db, $caller);
            $intent = ['i.installation_ref' => $caller->installationRef, 'i.seller_ref' => $caller->sellerRef,
                'i.environment' => $caller->environment, 'i.billing_account_ref' => $accountId,
                'i.business_intent_ref' => $reservationId, 'i.currency' => 'RUB'];
            if ($providerOutcome === 'proven_not_sent') {
                $row = $db->table('commerce.billium_settlement_intent as i')->where($intent)
                    ->join('commerce.billium_settlement_intent_closure as c', 'c.settlement_intent_id', '=', 'i.id')
                    ->join('commerce.billium_collection_authorization as a', 'a.authorization_ref', '=', 'c.step_authorization_ref')
                    ->whereColumn('a.seller_ref', 'i.seller_ref')->whereColumn('a.environment', 'i.environment')
                    ->whereColumn('a.installation_ref', 'i.installation_ref')->whereColumn('a.billing_account_ref', 'i.billing_account_ref')
                    ->whereColumn('a.currency', 'i.currency')->where('a.amount_minor', $amountMinor)
                    ->whereColumn('a.business_intent_ref', 'i.business_intent_ref')->where('a.operation_ref', $operationId)->where('i.status', 'closed_no_effect')->sole(['c.proof_evidence_ref']);
                [$state, $status, $evidence] = ['released', 'reconciled_released', $row->proof_evidence_ref];
            } else {
                $row = $db->table('commerce.billium_settlement_intent as i')->where($intent)
                    ->join('commerce.billium_payment as p', 'p.settlement_intent_id', '=', 'i.id')
                    ->join('commerce.billium_observed_payment as o', function ($join) {
                        foreach (['installation_ref', 'seller_ref', 'environment', 'source_authority', 'source_lineage', 'operation_ref'] as $column) {
                            $join->on('o.'.$column, '=', 'p.'.$column);
                        }
                    })->where('p.operation_ref', $operationId)->where('p.kind', 'charge')->where('o.kind', 'charge')
                    ->where('p.financial_hold', false)->whereColumn('p.applied_revision', 'o.revision')
                    ->whereColumn('p.currency', 'i.currency')->whereColumn('p.currency', 'o.currency')->where('o.requested_minor', $amountMinor)
                    ->sole(['o.state', 'o.captured_minor', 'o.refunded_minor', 'o.evidence_ref']);
                [$state, $status] = match (true) {
                    in_array($providerOutcome, ['confirmed_settled', 'succeeded'], true) && $row->state === 'succeeded'
                        && (int) $row->captured_minor === $amountMinor && (int) $row->refunded_minor === 0 => ['captured', 'reconciled_captured'],
                    $providerOutcome === 'failed' && in_array($row->state, ['failed', 'cancelled'], true)
                        && (int) $row->captured_minor === 0 => ['released', 'reconciled_released'],
                    $providerOutcome === 'reversed' && (int) $row->refunded_minor === $amountMinor
                        && (int) $row->captured_minor === $amountMinor => ['released', 'reconciled_released'],
                    in_array($providerOutcome, ['unknown', 'lost_accept', 'timeout_unknown'], true)
                        && in_array($row->state, ['unknown', 'pending'], true) => ['reserved_unknown_hold', 'held_unknown_pending_reconcile'],
                    default => throw new RuntimeException('external_money_evidence_mismatch'),
                };
                $evidence = $row->evidence_ref;
            }
            if ($state === 'released' && $providerOutcome !== 'reversed' && (clone $journal)
                ->where(['account_id' => $accountId, 'reservation_id' => $reservationId, 'receipt_payload->reservationState' => 'captured'])->exists()) {
                throw new RuntimeException('cannot_release_already_captured_reservation');
            }
            $receipt = new ExternalMoneyReconciliationReceipt($status, $accountId, $reservationId, $operationId,
                $providerOutcome, $state, $amountMinor, 'edufy.billing', $cutoverAdmitted, witnessKind: $evidence);
            $journal->insert($key + ['input_digest' => $digest, 'evidence_ref' => $evidence,
                'receipt_payload' => json_encode($receipt, JSON_THROW_ON_ERROR)]);

            return $receipt;
        });
    }

    private function scopedDigest(Caller $caller, array $request): string
    {
        return hash('sha256', json_encode([$caller->installationRef, $caller->sellerRef, $caller->environment, $request], JSON_THROW_ON_ERROR));
    }

    private function replay(string $digest, string $storedDigest, string $payload): array
    {
        if (! hash_equals($storedDigest, $digest)) {
            throw new RuntimeException('billium_idempotency_conflict');
        }

        return ['replayed' => true] + json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    }
}
