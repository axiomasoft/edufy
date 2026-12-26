<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\RustPaymentReconcileAdapter;
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billium\Core\Database\RlsSessionContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;

final readonly class PaymentReconcileHandlers
{
    public function __construct(private EdufyAuthorityVerifier $authority) {}

    public function authorize(OperationRequest $request): string
    {
        return $this->authority->authorizeManagement($request, null);
    }

    public function prepare(OperationRequest $request): void
    {
        if (config('billium_rust.engine') === EdufyBilliumRustConfig::ENGINE_RUST) {
            [$seller, , , $profile] = DocumentListHandlers::account(DB::connection(), $request);
            app(RustPaymentReconcileAdapter::class)->prepare($request, $seller, $profile, $request->payload);
        }
    }

    public function handle(OperationRequest $request): HandlerResult
    {
        $db = DB::connection();
        if ($db->transactionLevel() === 0) {
            throw new WireException(ErrorCode::Unavailable);
        }
        [$seller, $environment, $installation, $profile] = DocumentListHandlers::account($db, $request);
        if (config('billium_rust.engine') === EdufyBilliumRustConfig::ENGINE_RUST) {
            [$outcome, $operation] = app(RustPaymentReconcileAdapter::class)->decide($request, $seller, $profile, $request->payload);

            // Wire v1 exposes pending for retryable projection lag and manual review.
            return $this->record($request, $profile, $operation, match ($outcome) {
                'pending_projection', 'manual_review' => 'pending',
                'failed', 'succeeded' => $outcome,
                default => throw new WireException(ErrorCode::Unavailable),
            });
        }
        RlsSessionContext::applyForValues($db, $installation, $seller, $environment);
        $payload = $request->payload;
        $invoice = $db->table('commerce.billium_invoice')->where([
            'installation_ref' => $installation, 'seller_ref' => $seller, 'environment' => $environment,
            'billing_account_ref' => $profile->billium_account_ref, 'invoice_ref' => $payload['invoice_ref'], 'currency' => $payload['currency'],
        ])->first(['id', 'status']);
        if ($invoice === null) {
            throw new WireException(ErrorCode::NotFound);
        }
        $matches = $db->table('commerce.billium_payment as p')
            ->join('commerce.billium_allocation as a', 'a.payment_id', '=', 'p.id')
            ->join('commerce.billium_obligation as o', 'o.id', '=', 'a.obligation_id')
            ->leftJoin('commerce.billium_execution_operation as x', static fn ($join) => $join
                ->on('x.installation_ref', '=', 'p.installation_ref')->on('x.seller_ref', '=', 'p.seller_ref')
                ->on('x.environment', '=', 'p.environment')->on('x.operation_ref', '=', 'p.operation_ref'))
            ->join('commerce.billium_observed_payment as f', static fn ($join) => $join
                ->on('f.installation_ref', '=', 'p.installation_ref')->on('f.seller_ref', '=', 'p.seller_ref')
                ->on('f.environment', '=', 'p.environment')->on('f.source_authority', '=', 'p.source_authority')
                ->on('f.source_lineage', '=', 'p.source_lineage')->on('f.operation_ref', '=', 'p.operation_ref')
                ->on('f.revision', '=', 'p.applied_revision'))
            ->where([
                'p.installation_ref' => $installation, 'p.seller_ref' => $seller, 'p.environment' => $environment,
                'p.billing_account_ref' => $profile->billium_account_ref, 'p.currency' => $payload['currency'],
                'p.kind' => 'charge', 'p.financial_hold' => false, 'o.billed_invoice_id' => $invoice->id,
                'f.evidence_ref' => $payload['bank_statement_doc_id'],
            ])
            ->whereRaw("(f.received_at AT TIME ZONE 'UTC')::date = ?::date", [$payload['value_date']])
            ->groupBy('p.operation_ref', 'p.captured_minor', 'p.refunded_minor', 'f.state', 'x.state')
            ->select(['p.operation_ref', 'p.captured_minor', 'p.refunded_minor', 'f.state as observed_state', 'x.state as execution_state'])
            ->selectRaw('sum(a.amount_minor) AS allocated_minor')->limit(2)->get();
        $payment = $matches->count() === 1 ? $matches->first() : null;
        $consistent = $payment !== null && $profile->inn === $payload['payer_inn']
            && (int) $payment->allocated_minor === $payload['amount_minor']
            && (int) $payment->captured_minor - (int) $payment->refunded_minor >= $payload['amount_minor']
            && $payment->observed_state === 'succeeded'
            && ($payload['mode'] === 'bank_transfer_confirm' || $payment->execution_state === 'succeeded');
        $outcome = match (true) {
            $consistent => 'succeeded',
            $invoice->status === 'void' || $profile->inn !== $payload['payer_inn'] || $payment !== null || $matches->count() > 1 => 'failed',
            default => 'pending',
        };

        return $this->record($request, $profile, $payment->operation_ref ?? null, $outcome);
    }

    private function record(OperationRequest $request, object $profile, ?string $operation, string $outcome): HandlerResult
    {
        $db = DB::connection();
        $payload = $request->payload;
        $result = [
            'payment_operation_ref' => $operation ?? $request->operationId,
            'outcome' => $outcome,
            'allocated_invoice_ref' => $payload['invoice_ref'],
        ];
        // Store the reconciliation result alongside the Wire receipt. Only authenticated Billium observations
        // can make a payment succeeded; submitting a document selector does not post funds.
        $db->table('commerce.bil_external_money_reconciliations')->insert([
            'account_id' => $profile->billium_account_ref, 'reservation_id' => 'invoice:'.$payload['invoice_ref'],
            'operation_id' => $request->operationId, 'input_digest' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            'evidence_ref' => $payload['bank_statement_doc_id'], 'receipt_payload' => json_encode($result, JSON_THROW_ON_ERROR),
        ]);

        return new HandlerResult(['result' => $result]);
    }
}
