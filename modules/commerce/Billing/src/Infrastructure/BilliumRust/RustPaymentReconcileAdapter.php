<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billium\Laravel\ProblemException;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Http\Client\ConnectionException;
use LogicException;
use UnexpectedValueException;
use WeakMap;

final readonly class RustPaymentReconcileAdapter
{
    /** @var WeakMap<object,array> */
    private WeakMap $observations;

    /** @param Closure(string,string):array<string,mixed> $paymentStatusLive */
    public function __construct(
        private Connection $db,
        private EdufyBilliumRustConfig $config,
        private Closure $paymentStatusLive,
    ) {
        $this->observations = new WeakMap;
    }

    /** Wire invokes prepare only after authorization, before entering its atomic phase. */
    public function prepare(object $request, string $seller, object $profile, array $payload): void
    {
        unset($this->observations[$request]);
        if ($this->db->transactionLevel() !== 0 || $this->db->getPdo()->inTransaction()) {
            throw new LogicException('Payment live read requires Tx0');
        }
        $candidate = $this->candidate($seller, $profile, $payload, false);
        if ($candidate === null || $candidate[0]->has_open_discrepancy || $candidate[1]->state === 'succeeded'
            || ! $this->negativeCandidate($candidate[0])) {
            return;
        }
        [$payment, $saga] = $candidate;
        try {
            $live = ($this->paymentStatusLive)($seller, $payment->operation_ref);
        } catch (ConnectionException|ProblemException|UnexpectedValueException) {
            // Unavailable or unverifiable evidence cannot authorize a negative decision.
            return;
        }
        $result = $live['result'] ?? $live;
        $asOf = $result['as_of_seq'] ?? $live['as_of_seq'] ?? null;
        $seq = is_string($asOf) || is_int($asOf) ? filter_var($asOf, FILTER_VALIDATE_INT) : false;
        $status = $result['status'] ?? null;
        if (! $seq || $seq < max($saga->min_required_seq, $payment->source_seq)
            || ! in_array($status, ['failed', 'canceled'], true)
            || ($result['seller_ref'] ?? $seller) !== $seller
            || ($result['payment_ref'] ?? $payment->operation_ref) !== $payment->operation_ref
            || ($result['has_open_discrepancy'] ?? false) !== false) {
            return;
        }
        $this->observations[$request] = [$saga->acquisition_id, $saga->version, $seq, $status];
    }

    /** @return array{string,string|null} Internal decision and matched operation. */
    public function decide(object $request, string $seller, object $profile, array $payload): array
    {
        if ($this->db->transactionLevel() === 0) {
            throw new LogicException('Payment decision requires a Wire transaction');
        }
        $candidate = $this->candidate($seller, $profile, $payload, true);
        if ($candidate === null) {
            return ['pending_projection', null];
        }
        [$payment, $saga] = $candidate;
        $operation = $payment->operation_ref;
        if ($payment->has_open_discrepancy) {
            // The consumer has already routed billing.discrepancy.recorded for manual reconciliation.
            return ['manual_review', $operation];
        }
        if ($payment->observed_state === 'succeeded'
            && ($payload['mode'] === 'bank_transfer_confirm' || $payment->execution_state === 'succeeded')
            && (int) $payment->allocated_minor === $payload['amount_minor']
            && (int) $payment->captured_minor - (int) $payment->refunded_minor >= $payload['amount_minor']
            && $saga->state !== 'failed') {
            return ['succeeded', $operation];
        }
        if (! $this->negativeCandidate($payment) || ! isset($this->observations[$request]) || $saga->state === 'succeeded') {
            return ['pending_projection', $operation];
        }
        [$id, $version, $seq, $status] = $this->observations[$request];
        // Preserve the request-scoped observation across atomic retries after a rollback.
        // min_required_seq is raised at admission and monotonically on later saga transitions.
        if ($saga->acquisition_id !== $id || $saga->version !== $version
            || $seq < max($saga->min_required_seq, $payment->source_seq)) {
            return ['pending_projection', $operation];
        }
        $this->db->statement(<<<'SQL'
            INSERT INTO commerce.bil_payment_reconcile_projections AS current
                (seller_ref, operation_ref, invoice_ref, billing_account_ref, currency, observed_state, execution_state, source_seq)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (seller_ref, operation_ref, invoice_ref) DO UPDATE SET
                observed_state = EXCLUDED.observed_state, execution_state = EXCLUDED.execution_state,
                source_seq = EXCLUDED.source_seq, updated_at = CURRENT_TIMESTAMP
            WHERE EXCLUDED.source_seq > current.source_seq
            SQL, [$seller, $operation, $payment->invoice_ref, $payment->billing_account_ref, $payment->currency, $status, $status, $seq]);
        if ($saga->state !== 'failed') {
            $this->db->table('commerce.bil_acquisitions')->where('acquisition_id', $id)->update([
                'state' => 'failed', 'version' => $version + 1, 'min_required_seq' => $seq, 'updated_at' => new DateTimeImmutable,
            ]);
        }

        return ['failed', $operation];
    }

    private function negativeCandidate(object $payment): bool
    {
        return in_array($payment->observed_state, ['failed', 'canceled'], true)
            || in_array($payment->execution_state, ['failed', 'canceled'], true);
    }

    /** @return array{object,object}|null */
    private function candidate(string $seller, object $profile, array $payload, bool $lock): ?array
    {
        if ($profile->inn !== $payload['payer_inn']) {
            return null;
        }
        $cursor = $this->db->table('commerce.bil_projection_cursors')->where('seller_ref', $seller);
        $cursor = ($lock ? $cursor->lockForUpdate() : $cursor)->first();
        if ($cursor === null || $cursor->halted_gap) {
            return null;
        }
        $rows = $this->db->table('commerce.bil_payment_reconcile_projections')->where([
            'seller_ref' => $seller, 'billing_account_ref' => $profile->billium_account_ref,
            'invoice_ref' => $payload['invoice_ref'], 'currency' => $payload['currency'],
            'evidence_ref' => $payload['bank_statement_doc_id'], 'value_date_utc' => $payload['value_date'],
        ])->limit(2)->get();
        if ($rows->count() !== 1) {
            return null;
        }
        $payment = $rows->sole();
        $identity = ['seller_ref' => $seller, 'operation_ref' => $payment->operation_ref];
        if ($cursor->applied_seq < $payment->source_seq) {
            return null;
        }
        // A discrepancy on any allocation of the payment blocks every invoice.
        $payment->has_open_discrepancy = $this->db->table('commerce.bil_payment_reconcile_projections')
            ->where($identity)->where('has_open_discrepancy', true)->exists();
        $sagas = $this->db->table('commerce.bil_acquisitions')->where([
            'seller_ref' => $seller, 'payment_ref' => $payment->operation_ref, 'invoice_ref' => $payment->invoice_ref,
            'shadow_only' => false, 'authority_epoch' => $this->config->authorityEpochFor($seller),
        ])->where('acquisition_kind', '<>', 'refund')->whereNotIn('state', ['requested', 'compensated']);
        $saga = ($lock ? $sagas->lockForUpdate() : $sagas)->first();
        if ($saga === null || $cursor->applied_seq < $saga->min_required_seq) {
            return null;
        }

        return [$payment, $saga];
    }
}
