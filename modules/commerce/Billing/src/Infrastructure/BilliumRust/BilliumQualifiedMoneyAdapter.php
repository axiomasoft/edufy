<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Contracts\Cutover\BilliumCutoverDecision;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Contracts\Cutover\ExternalMoneyReconciliationReceipt;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ScopeRequired;

/** Rust-only monetary qualification and external money reconciliation adapter (zero PHP Billium tables). */
final readonly class BilliumQualifiedMoneyAdapter implements BilliumCutoverQualificationPort
{
    public function __construct(
        private EdufyBilliumRustConfig $config,
        private HostAuthorityCredentials $authority,
        private TenantRuntime $tenant,
    ) {}

    public function qualifyAdapterParityAndUnits(
        string $accountId, string $reservationId, string $usageEventId, int $amountMinor,
        string $currency, int $precisionScale, int $backfillSeq, bool $cutoverAdmitted = false,
    ): BilliumCutoverDecision {
        if ($currency !== 'RUB') {
            throw new InvalidArgumentException('billium_cutover_requires_rub');
        }
        if ($precisionScale !== 2 || $amountMinor <= 0 || $backfillSeq < 1
            || trim($accountId) === '' || trim($reservationId) === '' || trim($usageEventId) === '') {
            throw new InvalidArgumentException('invalid_monetary_qualification');
        }
        TransactionGuard::assertTx0();
        $seller = $this->resolveSeller();
        $request = compact('accountId', 'reservationId', 'usageEventId', 'amountMinor', 'currency', 'precisionScale', 'backfillSeq', 'cutoverAdmitted');
        $digest = $this->scopedDigest($seller, $request);
        $db = DB::connection($this->config->connection);
        $replay = $this->qualifyUnderLock($db, $seller, $request, $digest, ready: false);
        if ($replay !== null) {
            return $replay;
        }
        if ($this->config->engine !== EdufyBilliumRustConfig::ENGINE_RUST) {
            throw new RuntimeException('billium_rust_engine_required');
        }

        return $this->qualifyUnderLock($db, $seller, $request, $digest, ready: true);
    }

    private function qualifyUnderLock(Connection $db, string $seller, array $request, string $digest, bool $ready): ?BilliumCutoverDecision
    {
        return $this->transactWithAccountHeadLock($db, $request['accountId'], function (int $head) use ($db, $seller, $request, $digest, $ready) {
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
            $witness = 'sha256:'.hash('sha256', CanonicalDigest::json([$this->config->installationRef, $seller, $this->config->environment, 'rust']));
            $decision = new BilliumCutoverDecision(...($request + [
                'qualified' => true, 'status' => 'qualified', 'writerCustodyOwner' => 'edufy.billing', 'witnessKind' => $witness,
            ]));
            $journal->insert($key + [
                'reservation_id' => $request['reservationId'],
                'usage_event_id' => $request['usageEventId'],
                'request_digest' => $digest,
                'decision_payload' => json_encode($decision, JSON_THROW_ON_ERROR),
            ]);
            $db->table('commerce.bil_monetary_qualification_heads')->where('account_id', $request['accountId'])
                ->update(['last_backfill_seq' => $request['backfillSeq'], 'updated_at' => $db->raw('now()')]);

            return $decision;
        });
    }

    public function reconcileExternalMoneyOutcome(
        string $accountId, string $reservationId, string $operationId, string $providerOutcome,
        int $amountMinor, bool $cutoverAdmitted = false,
    ): ExternalMoneyReconciliationReceipt {
        if ($amountMinor <= 0 || trim($accountId) === '' || trim($reservationId) === '' || trim($operationId) === '') {
            throw new InvalidArgumentException('invalid_external_money_input');
        }
        TransactionGuard::assertTx0();
        $seller = $this->resolveSeller();
        $db = DB::connection($this->config->connection);
        $key = ['account_id' => $accountId, 'reservation_id' => $reservationId, 'operation_id' => $operationId];
        $digest = $this->scopedDigest($seller, [$key, $providerOutcome, $amountMinor, $cutoverAdmitted]);

        return $this->transactWithAccountHeadLock($db, $accountId, function () use (
            $db, $key, $digest, $seller, $accountId, $reservationId, $operationId, $providerOutcome, $amountMinor, $cutoverAdmitted,
        ) {
            $journal = $db->table('commerce.bil_external_money_reconciliations');
            $stored = (clone $journal)->where($key)->first();
            if ($stored !== null) {
                return new ExternalMoneyReconciliationReceipt(...$this->replay($digest, $stored->input_digest, $stored->receipt_payload));
            }
            if ($providerOutcome === 'proven_not_sent') {
                $saga = $db->table('commerce.bil_acquisitions')->where([
                    'seller_ref' => $seller,
                    'payment_ref' => $operationId,
                    'shadow_only' => false,
                ])->whereIn('state', ['compensated', 'failed'])->first(['acquisition_id', 'state']);
                if ($saga !== null) {
                    $state = 'released';
                    $status = 'reconciled_released';
                    $evidence = 'rust:not_sent:'.$saga->acquisition_id.':'.$saga->state;
                } else {
                    $row = $db->table('commerce.bil_payment_reconcile_projections')->where([
                        'seller_ref' => $seller,
                        'billing_account_ref' => $accountId,
                        'operation_ref' => $operationId,
                        'currency' => 'RUB',
                    ])->first();
                    if ($row === null || (int) $row->captured_minor !== 0
                        || ! in_array($row->observed_state, ['failed', 'canceled', 'cancelled', 'closed_no_effect'], true)) {
                        throw new RuntimeException('external_money_evidence_mismatch');
                    }
                    $state = 'released';
                    $status = 'reconciled_released';
                    $evidence = (string) ($row->evidence_ref ?? 'rust:not_sent:'.$operationId.':'.$row->source_seq);
                }
            } else {
                $row = $db->table('commerce.bil_payment_reconcile_projections')->where([
                    'seller_ref' => $seller,
                    'billing_account_ref' => $accountId,
                    'operation_ref' => $operationId,
                    'currency' => 'RUB',
                ])->first();
                if ($row === null) {
                    throw new RuntimeException('external_money_evidence_mismatch');
                }
                [$state, $status] = match (true) {
                    in_array($providerOutcome, ['confirmed_settled', 'succeeded'], true) && $row->observed_state === 'succeeded'
                        && (int) $row->captured_minor === $amountMinor && (int) $row->refunded_minor === 0 => ['captured', 'reconciled_captured'],
                    $providerOutcome === 'failed' && in_array($row->observed_state, ['failed', 'canceled', 'cancelled'], true)
                        && (int) $row->captured_minor === 0 => ['released', 'reconciled_released'],
                    $providerOutcome === 'reversed' && (int) $row->refunded_minor === $amountMinor
                        && (int) $row->captured_minor === $amountMinor => ['released', 'reconciled_released'],
                    in_array($providerOutcome, ['unknown', 'lost_accept', 'timeout_unknown'], true)
                        && in_array($row->observed_state, ['unknown', 'pending'], true) => ['reserved_unknown_hold', 'held_unknown_pending_reconcile'],
                    default => throw new RuntimeException('external_money_evidence_mismatch'),
                };
                if ($state === 'released' && $providerOutcome !== 'reversed' && (clone $journal)
                    ->where(['account_id' => $accountId, 'reservation_id' => $reservationId, 'receipt_payload->reservationState' => 'captured'])->exists()) {
                    throw new RuntimeException('cannot_release_already_captured_reservation');
                }
                $evidence = (string) ($row->evidence_ref ?? 'rust:'.$operationId.':'.$row->source_seq);
            }
            $receipt = new ExternalMoneyReconciliationReceipt($status, $accountId, $reservationId, $operationId,
                $providerOutcome, $state, $amountMinor, 'edufy.billing', $cutoverAdmitted, witnessKind: $evidence);
            $journal->insert($key + ['input_digest' => $digest, 'evidence_ref' => $evidence,
                'receipt_payload' => json_encode($receipt, JSON_THROW_ON_ERROR)]);

            return $receipt;
        });
    }

    private function transactWithAccountHeadLock(Connection $db, string $accountId, Closure $operation): mixed
    {
        return $db->transaction(static function () use ($db, $accountId, $operation) {
            $heads = $db->table('commerce.bil_monetary_qualification_heads');
            $heads->insertOrIgnore(['account_id' => $accountId, 'last_backfill_seq' => 0, 'updated_at' => $db->raw('now()')]);

            return $operation((int) $heads->where('account_id', $accountId)->lockForUpdate()->value('last_backfill_seq'));
        });
    }

    private function resolveSeller(): string
    {
        $state = $this->tenant->current();

        return match ($state->kind) {
            ContextKind::Active => 'seller:'.$state->context->identity->namespace.':'.$state->context->identity->id,
            ContextKind::Central => $this->config->defaultSellerRef,
            default => throw new ScopeRequired,
        };
    }

    private function scopedDigest(string $seller, array $request): string
    {
        return hash('sha256', json_encode([$this->config->installationRef, $seller, $this->config->environment, $request], JSON_THROW_ON_ERROR));
    }

    private function replay(string $digest, string $storedDigest, string $payload): array
    {
        if (! hash_equals($storedDigest, $digest)) {
            throw new RuntimeException('billium_idempotency_conflict');
        }

        return ['replayed' => true] + json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    }
}
