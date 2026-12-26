<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Infrastructure\BilliumRust\RustPaymentReconcileAdapter;
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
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
        [$seller, , , $profile] = DocumentListHandlers::account(DB::connection(), $request);
        app(RustPaymentReconcileAdapter::class)->prepare($request, $seller, $profile, $request->payload);
    }

    public function handle(OperationRequest $request): HandlerResult
    {
        $db = DB::connection();
        if ($db->transactionLevel() === 0) {
            throw new WireException(ErrorCode::Unavailable);
        }
        [$seller, , , $profile] = DocumentListHandlers::account($db, $request);
        [$outcome, $operation] = app(RustPaymentReconcileAdapter::class)->decide($request, $seller, $profile, $request->payload);

        // Wire v1 exposes pending for retryable projection lag and manual review.
        return $this->record($request, $profile, $operation, match ($outcome) {
            'pending_projection', 'manual_review' => 'pending',
            'failed', 'succeeded' => $outcome,
            default => throw new WireException(ErrorCode::Unavailable),
        });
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
