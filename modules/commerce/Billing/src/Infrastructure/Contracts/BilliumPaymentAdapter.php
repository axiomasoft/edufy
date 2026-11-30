<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Contracts;

use Billing\Contracts\Fulfillment\RefundFinalizeRequest;
use Billing\Contracts\Payments\{BillingPaymentPort, CheckoutPaymentRequest, CheckoutPaymentStatus, CheckoutRefundRequest, CheckoutRefundStatus};
use Billing\Contracts\Segments\CanonicalRef;
use Billing\Infrastructure\Billium\Documents\EdufyDocumentRenderer;
use Billing\Infrastructure\Billium\Payments\{EdufyDispatchEgress, EdufyMerchantCredentials};
use Billium\Contracts\Contracts\Codec;
use Billium\Contracts\Data\{Currency, Money};
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Contracts\Runner\{OperationRunner, TransactionContext};
use Billium\Core\Data\Runner\OperationSpec;
use Billium\Core\Data\Runtime\FinancialScope;
use Billium\Core\Database\{BilliumSchema, RlsSessionContext};
use Billium\Core\Enums\Modules\ModuleOperationClass;
use Billium\Core\Enums\Runtime\FinancialMode;
use Billium\Ledger\Contracts\LedgerParticipants;
use Billium\Execution\Contracts\EvidenceReducer;
use Billium\Contracts\Enums\ProblemCode;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Documents\Contracts\{DocumentFinalizationService, DocumentRenderService, LegalDocumentIssuer};
use Billium\Documents\Data\{CreateDocumentDraft, DocumentLineBasis, DocumentScope, IssueClosingDocument, IssueLegalDocument, ReadDocumentRender, RequestDocumentRender};
use Billium\Documents\Enums\{DiscountTaxOrder, DocumentType, TaxConvention};
use Billium\Execution\Contracts\{AttemptWorker, ExecutionOriginResolver, ExecutionQueries, ExecutionStore, MerchantRegistry, RefundCommands, RootPaymentCommands};
use Billium\Execution\Contracts\Fiscal\FiscalOrchestrator;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Enums\{AttemptState, NamespaceState};
use Billium\Ledger\Contracts\{Ledger, LedgerQueries};
use Billium\Ledger\Data\Invoices\{CreateInvoice, CreditNoteLine, CreditNoteMode, InvoiceLineInput, IssueCreditNote};
use Billium\Ledger\Data\Obligations\RecordObligation;
use Billium\Ledger\Data\Runtime\BillingAccountScope;
use Billium\Ledger\Data\Settlements\DeclareSettlementIntent;
use Billium\Core\Data\Runtime\Caller;
use Billing\Infrastructure\Billium\Payments\EdufyExecutionReadiness;
use Closure;
use DateTimeImmutable;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\{ContextState, Purpose};
use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Ramsey\Uuid\Uuid;

final readonly class BilliumPaymentAdapter implements BillingPaymentPort
{
    public function __construct(
        private CallerContext $caller,
        private Ledger $ledger,
        private ExecutionStore $store,
        private ExecutionQueries $queries,
        private AttemptWorker $worker,
        private MerchantRegistry $merchants,
    ) {}

    public static function checkoutCaller(CallerContext $inner, TenantRuntime $tenant): CallerContext
    {
        return new CheckoutFinancialCaller($inner, $tenant);
    }

    public static function forCheckout(Closure $operation): mixed
    {
        $caller = app(CallerContext::class);
        return $caller instanceof CheckoutFinancialCaller ? $caller->run($operation) : $operation();
    }

    private function scope(): ExecutionScope
    {
        $caller = $this->caller->current();
        $namespace = config('edufy-billing-host.execution.callback_namespace');
        if (!$namespace || !in_array($namespace, $caller->intentOwnerNamespaces, true)) {
            throw new DomainException('Checkout namespace is unavailable for this caller.');
        }
        return new ExecutionScope($caller->installationRef, $caller->sellerRef, $caller->environment, $namespace);
    }

    private function command(string $reference, string $kind, ExecutionScope $scope, Money $money, DateTimeImmutable $at, array $fields): object
    {
        return (new Codec)->decode(json_encode([
            'schema' => $kind, 'commandKey' => Uuid::uuid5(Uuid::NAMESPACE_URL, $kind.'/'.$reference)->toString(),
            'installationRef' => $scope->installationRef, 'environment' => $scope->environment, 'sellerRef' => $scope->sellerRef,
            'operationRef' => $reference, 'money' => $money->toWire(), 'requestedAt' => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
        ] + $fields, JSON_THROW_ON_ERROR));
    }

    public function initiateAcquiringPayment(CheckoutPaymentRequest $request): CheckoutPaymentStatus
    {
        return self::forCheckout(fn () => $this->acquire($request));
    }

    private function acquire(CheckoutPaymentRequest $request): CheckoutPaymentStatus
    {
        $scope = $this->scope();
        $key = $request->paymentReference;
        [$account, $basis] = $this->issueDocuments($request, $scope, false);
        $intent = 'intent:'.$key;
        $origin = app(ExecutionOriginResolver::class)->resolve($scope, $key, $intent);
        $selection = new FinancialScope($scope->installationRef, $scope->sellerRef, $scope->environment,
            $scope->intentOwnerNamespace, $origin->executionProfile);
        $declare = new DeclareSettlementIntent('declare:'.$key, $account, $intent, $request->currency,
            array_column($basis, 'obligationRef'), requestedMinor: $request->amountMinor);
        app(OperationRunner::class)->run(new OperationSpec('ledger.checkout_settlement_intent', $scope->sellerRef,
            $scope->environment, FinancialMode::Active, ModuleOperationClass::NewIntent, ['ledger', 'platform'], financialScope: $selection),
            fn (TransactionContext $ctx) => app(LedgerParticipants::class)->declareSettlementIntent($ctx, $declare))->orThrow();
        $revision = config('edufy-billing-host.execution.checkout_merchant_revision');
        $merchant = $this->merchants->forAdmission($scope, $revision ?? throw new LogicException('Missing checkout merchant revision.'));
        $command = $this->command($key, 'payment.execute.v1', $scope, new Money($request->amountMinor, Currency::of($request->currency)),
            $request->placedAt, ['operationKind' => 'charge', 'source' => ['context' => 'checkout', 'intentRef' => $intent, 'orderRef' => $request->orderRef],
                'executionProfile' => $origin->executionProfile, 'routingEpoch' => $origin->routingEpoch,
                'merchantAccountRef' => $merchant->merchantAccountRef, 'bindingRevision' => $revision]);
        app(RootPaymentCommands::class)->admit($scope, $command)->orThrow();
        $this->dispatch($scope, $key);
        return $this->paymentStatus($scope, $key, recover: false) ?? throw new LogicException('Admitted payment is absent.');
    }

    private function dispatch(ExecutionScope $scope, string $reference): void
    {
        $attempt = $this->store->attemptForOperation($scope, $reference) ?? throw new LogicException('Missing admitted attempt.');
        if ($attempt->state === AttemptState::Admitted) {
            $this->worker->dispatch($scope, $attempt->attemptRef, 'edufy-checkout', new DateTimeImmutable('+60 seconds'))->orThrow();
            $this->reduceEvidence($scope, $reference);
        }
    }

    /** Apply durable provider facts in order, including facts retained just before a worker died. */
    private function reduceEvidence(ExecutionScope $scope, string $operation): void
    {
        $db = DB::connection(config('billium.connection'));
        $work = $db->transaction(function () use ($db, $scope, $operation) {
            RlsSessionContext::apply($db, $this->caller->current(), ['billium.intent_owner_namespace' => $scope->intentOwnerNamespace]);
            return $db->table(BilliumSchema::qualify('billium_execution_provider_work').' as w')
                ->join(BilliumSchema::qualify('billium_execution_provider_evidence').' as e', function ($join) {
                    foreach (['installation_ref', 'environment', 'seller_ref', 'evidence_ref'] as $field) {
                        $join->on('e.'.$field, '=', 'w.'.$field);
                    }
                })->where(['w.installation_ref' => $scope->installationRef, 'w.environment' => $scope->environment,
                    'w.seller_ref' => $scope->sellerRef, 'e.intent_owner_namespace' => $scope->intentOwnerNamespace,
                    'w.operation_hint' => $operation, 'w.state' => 'due'])
                ->orderBy('w.id')->pluck('w.work_ref');
        });
        foreach ($work as $ref) {
            app(EvidenceReducer::class)->reduce($ref);
        }
    }

    public function initiateRefund(CheckoutRefundRequest $request): CheckoutRefundStatus
    {
        return self::forCheckout(fn () => $this->submitRefund($request));
    }

    private function submitRefund(CheckoutRefundRequest $request): CheckoutRefundStatus
    {
        $scope = $this->scope();
        $freeze = DB::table('trf_grant_freezes')->where(['space_id' => config('tariffler.space_id'), 'id' => $request->freezeToken,
            'state' => 'frozen', 'reason' => 'checkout_refund'])->first();
        $evidence = new \Tariffler\Core\Data\Ref('edufy', 'refund', $request->refundReference);
        if ($freeze === null || \Tariffler\Core\Data\Ref::fromKey($freeze->evidence_ref)?->key() !== $evidence->key()) {
            throw new DomainException('Refund authorization is no longer active.');
        }
        $original = $this->store->operation($scope, $request->paymentReference) ?? throw new DomainException('Original payment is unavailable.');
        $command = $this->command($request->refundReference, 'payment.refund.v1', $scope,
            new Money($request->amountMinor, Currency::of($request->currency)), $request->requestedAt, [
                'originalOperationRef' => $request->paymentReference, 'source' => ['context' => 'checkout',
                    'intentRef' => $request->refundReference, 'orderRef' => $original->binding->sourceOrderRef],
                'reasonCode' => 'returned_goods', 'category' => 'customer_return',
            ]);
        app(RefundCommands::class)->admit($scope, $command)->orThrow();
        $this->dispatch($scope, $request->refundReference);
        return $this->refundStatus($scope, $request->refundReference, recover: false) ?? throw new LogicException('Admitted refund is absent.');
    }

    private function lookup(ExecutionScope $scope, string $reference, bool $recover): ?\Billium\Contracts\Data\Envelopes\FindResult
    {
        if ($recover) {
            $this->reduceEvidence($scope, $reference);
        }
        $attempt = $this->store->attemptForOperation($scope, $reference);
        if ($attempt === null && $this->store->operation($scope, $reference) === null) {
            // All egress requires a durable Billium admission. A miss is conclusive only in a complete namespace.
            $history = $this->store->namespace($scope);
            if ($history->state !== NamespaceState::Open || $history->completenessReceiptRef === null) {
                throw new LogicException('Execution history unavailable.');
            }
            return null;
        }
        if ($recover && in_array($attempt?->state, [AttemptState::Admitted, AttemptState::Dispatching, AttemptState::Pending, AttemptState::Unknown], true)) {
            $this->worker->recover($scope, $attempt->attemptRef, 'edufy-checkout-recovery', new DateTimeImmutable('+60 seconds'))->orThrow();
            $this->reduceEvidence($scope, $reference);
        }
        $found = $this->queries->find($scope, $reference);
        return $found->status === 'absent' && $found->absenceCertificate !== null ? null : $found;
    }

    public function findPaymentByReference(string $reference): ?CheckoutPaymentStatus
    {
        return self::forCheckout(fn () => $this->findPayment($reference));
    }

    private function findPayment(string $reference): ?CheckoutPaymentStatus
    {
        if (str_starts_with($reference, 'b2b:')) {
            try {
                $invoice = app(LedgerQueries::class)->invoice('invoice:'.$reference);
            } catch (ProblemException $error) {
                if ($error->problem === ProblemCode::ReferenceUnknown) {
                    return null;
                }
                throw $error;
            }
            if ($invoice['legalDocumentRef'] === null) {
                return null;
            }
            $total = Money::fromWire($invoice['total']);
            $captured = Money::fromWire($invoice['allocated']);
            return new CheckoutPaymentStatus($captured->minor === $total->minor ? 'captured' : 'pending',
                $invoice['legalDocumentRef'], $total->currency->code, capturedMinor: $captured->minor === $total->minor ? $captured->minor : null);
        }
        return $this->paymentStatus($this->scope(), $reference, recover: true);
    }

    private function paymentStatus(ExecutionScope $scope, string $reference, bool $recover): ?CheckoutPaymentStatus
    {
        $found = $this->lookup($scope, $reference, $recover);
        if ($found === null) {
            return null;
        }
        $currency = $found->capturedTotal->currency->code;
        $status = match ($found->status) {
            'succeeded' => 'captured', 'failed-terminal' => 'failed', 'cancelled' => 'cancelled',
            'pending', 'accepted-unknown' => 'pending',
            default => throw new DomainException('Unrecognized Billium execution outcome.'),
        };
        if ($status === 'captured') {
            $this->registerReceipts($scope, $reference);
        }
        $url = $status === 'pending' ? $this->confirmationUrl($scope, $reference) : null;
        return new CheckoutPaymentStatus($url === null ? $status : 'requires_action', $reference, $currency,
            capturedMinor: $found->capturedTotal->minor, confirmationUrl: $url);
    }

    private function confirmationUrl(ExecutionScope $scope, string $reference): ?string
    {
        $attempt = $this->store->attemptForOperation($scope, $reference);
        $external = $attempt === null ? null : $this->store->providerOperationId($scope, $attempt->attemptRef);
        if ($external === null) {
            return null;
        }
        $merchant = $this->merchants->historical($scope, $reference);
        if ($merchant->driverId !== 'yookassa') {
            return null;
        }
        $credentials = app(EdufyMerchantCredentials::class);
        $auth = $credentials->material($credentials->resolve($merchant, 'lookup'), $merchant->merchantAccountRef, 'lookup');
        $payment = app(EdufyDispatchEgress::class)->request('GET', 'https://api.yookassa.ru/v3/payments/'.rawurlencode($external),
            ['auth' => [$auth['shopId'], $auth['secretKey']]])->throw()->json();
        if (($payment['id'] ?? null) !== $external || ($payment['metadata']['operation'] ?? null) !== $reference) {
            throw new DomainException('Provider confirmation identity mismatch.');
        }
        return $payment['confirmation']['confirmation_url'] ?? null;
    }

    public function findRefundByReference(string $reference): ?CheckoutRefundStatus
    {
        return self::forCheckout(fn () => $this->refundStatus($this->scope(), $reference, recover: true));
    }

    private function refundStatus(ExecutionScope $scope, string $reference, bool $recover): ?CheckoutRefundStatus
    {
        $found = $this->lookup($scope, $reference, $recover);
        return $found === null ? null : new CheckoutRefundStatus(match ($found->status) {
            'succeeded' => 'succeeded', 'failed-terminal', 'cancelled' => 'failed',
            'pending', 'accepted-unknown' => 'pending',
            default => throw new DomainException('Unrecognized Billium execution outcome.'),
        }, $reference);
    }

    public static function billingProfile(string $customer): object
    {
        $school = str_starts_with($customer, 'school:');
        $id = $school ? substr($customer, 7) : CanonicalRef::commerzUserId($customer);
        return DB::table('bil_billing_profiles as p')->join('bil_legal_entities as e', 'e.id', '=', 'p.legal_entity_id')
            ->where('e.owner_id', $id)->whereIn('e.owner_type', $school ? ['school'] : ['parent', 'student', 'tutor'])
            ->whereIn('e.status', ['active_individual', 'verified'])->whereNull('p.archived_at')->where('p.is_default', true)
            ->sole(['p.*', 'e.legal_name', 'e.legal_address', 'e.inn', 'e.kpp', 'e.owner_type', 'e.owner_id']);
    }

    public function issueB2bInvoice(CheckoutPaymentRequest $request): CheckoutPaymentStatus
    {
        return self::forCheckout(fn () => $this->issueInvoiceAndAct($request));
    }

    private function issueInvoiceAndAct(CheckoutPaymentRequest $request): CheckoutPaymentStatus
    {
        $scope = $this->scope();
        [, , $economic] = $this->issueDocuments($request, $scope, true);
        $docScope = new DocumentScope($scope->sellerRef, $scope->environment);
        $key = $request->paymentReference;
        $render = app(DocumentRenderService::class);
        $job = $render->requestRender(new RequestDocumentRender($docScope, 'render:'.$key, $economic, 'ru-primary', '1',
            'ru-primary-v1', 'ru', EdufyDocumentRenderer::NAME, EdufyDocumentRenderer::VERSION, 'edufy-primary-v1'));
        $render->executeRender($docScope, $job->renderRequestRef);
        $pdf = $render->readRender(new ReadDocumentRender($docScope, $economic, 'ru-primary', 'ru', renderRequestRef: $job->renderRequestRef));
        return new CheckoutPaymentStatus('pending', $economic, $request->currency, confirmationUrl: $pdf->temporaryUrl);
    }

    /** @return array{BillingAccountScope, list<DocumentLineBasis>, string} */
    private function issueDocuments(CheckoutPaymentRequest $request, ExecutionScope $scope, bool $closingAct): array
    {
        $customer = $request->customerRef ?? throw new DomainException('A billing customer is required.');
        $profile = self::billingProfile($customer);
        $account = new BillingAccountScope($scope->sellerRef, $scope->environment, $profile->billium_account_ref);
        $docScope = new DocumentScope($scope->sellerRef, $scope->environment);
        $documentProfile = $closingAct ? 'ru_b2b_school' : 'ru_b2c_individual';
        $key = $request->paymentReference;
        $lines = $request->lines;
        if ($lines === [] || array_sum(array_column($lines, 'total')) !== $request->amountMinor
            || array_sum(array_column($lines, 'tax')) !== $request->taxMinor) {
            throw new DomainException('Invoice lines must cover the exact checkout payment and its tax.');
        }
        $basis = $invoiceLines = [];
        foreach ($lines as $line) {
            $debt = 'debt:'.$key.':'.$line['id'];
            $digest = 'sha256:'.hash('sha256', json_encode([$request->orderRef, $line], JSON_THROW_ON_ERROR));
            $this->ledger->recordObligation(new RecordObligation('record:'.$debt, $account, $debt, 'checkout:'.$debt,
                $customer, $line['component'], new Money($line['total'], Currency::of($request->currency)), $digest))->orThrow();
            $invoiceLines[] = new InvoiceLineInput($debt, $line['tax'], ['orderLineId' => $line['id']]);
            $net = $line['total'] - $line['tax'];
            $unit = bcdiv(bcdiv((string) $net, '100', 2), (string) $line['quantity'], 8);
            $basis[] = new DocumentLineBasis($line['id'], $debt, $line['component'], (string) $line['quantity'],
                $unit, $net, 0, 'checkout', '0', $line['name']);
        }
        $this->ledger->createInvoice(new CreateInvoice('draft:'.$key, $account, 'invoice:'.$key, $customer, $invoiceLines))->orThrow();
        $issuer = app(LegalDocumentIssuer::class);
        $economic = 'invoice:'.$key;
        foreach (($closingAct ? [DocumentType::Invoice, DocumentType::Act] : [DocumentType::Invoice]) as $type) {
            $fin = 'final:'.$type->value.':'.$key;
            $finalizations = app(DocumentFinalizationService::class);
            $final = $finalizations->find($docScope, $fin);
            if ($final === null) {
                $final = $finalizations->createDraft(new CreateDocumentDraft($docScope, $fin, $type, $economic, 1,
                    'sha256:'.hash('sha256', json_encode([$economic, $basis], JSON_THROW_ON_ERROR)), $documentProfile, 1,
                    $request->currency, 2, TaxConvention::Exclusive, 'half_up', DiscountTaxOrder::DiscountBeforeTax, $basis,
                    ['legalName' => $profile->legal_name, 'taxId' => $profile->inn, 'kpp' => $profile->kpp,
                        'bik' => $profile->bik, 'accountNumber' => $profile->account_number, 'legalAddress' => $profile->legal_address, 'email' => $profile->contact_email],
                    ['taxPoint' => $request->placedAt->format(DATE_ATOM), 'reportingPeriodEnd' => $request->placedAt->format('Y-m-d'),
                        'billingAccountRef' => $account->billingAccountRef] + ($closingAct ? ['school_scope_id' => $profile->owner_id] : [])));
            }
            if ($final->approvedSnapshotDigest === null) {
                $final = $finalizations->finalizeWithTaxPort($docScope, $fin)->finalization;
            }
            if ($final->totalMinor !== $request->amountMinor || $final->taxMinor !== $request->taxMinor) {
                throw new DomainException('Invoice tax snapshot differs from the accepted quote.');
            }
            $args = [$economic, 1, $fin, $final->approvedSnapshotDigest, 'ru_standard_'.$type->value, $request->placedAt->format('Y')];
            if ($type === DocumentType::Invoice) {
                $receipt = $issuer->issueInvoiceDocument(new IssueLegalDocument('issue:'.$key, $account, $economic, ...$args, legalDocumentRef: 'legal:'.$key))->orThrow();
                $economic = $receipt->body['legalDocumentRef'];
            } else {
                $issuer->issueClosingDocument(new IssueClosingDocument('act:'.$key, $docScope, $type, ...$args))->orThrow();
            }
        }
        return [$account, $basis, $economic];
    }

    private function registerReceipts(ExecutionScope $scope, string $root): void
    {
        $fiscal = app(FiscalOrchestrator::class);
        foreach ($fiscal->syncActualEffectsForRoot($scope, $root, 'standalone-billium') as $intent) {
            $fiscal->dispatchIntent($scope, $intent->intentRef);
        }
    }

    public function creditNote(RefundFinalizeRequest $refund): void
    {
        self::forCheckout(fn () => $this->issueCreditNote($refund));
    }

    private function issueCreditNote(RefundFinalizeRequest $refund): void
    {
        $scope = $this->scope();
        $key = $refund->paymentReference;
        $invoice = app(LedgerQueries::class)->invoice('invoice:'.$key);
        $account = new BillingAccountScope($scope->sellerRef, $scope->environment, $invoice['billingAccountRef']);
        $eligible = array_values(array_filter($invoice['lines'], static fn ($line) =>
            $refund->orderLineId !== null && ($line['snapshot']->orderLineId ?? null) === $refund->orderLineId));
        if (count($eligible) !== 1) {
            throw new DomainException('The refund must identify one frozen invoice line.');
        }
        $debt = $eligible[0]['obligation']['obligationRef'];
        $this->ledger->issueCreditNote(new IssueCreditNote('credit:'.$refund->refundReference, $account, 'credit:'.$refund->refundReference,
            'invoice:'.$key, CreditNoteMode::ReverseAllocations, [new CreditNoteLine($debt,
                new Money($refund->refundAmountMinor, Currency::of($refund->currency)))], 'checkout_return'))->orThrow();
        $this->registerReceipts($scope, $key);
    }
}

/** The execution worker and callbacks share the configured merchant. Fetch authority before SQL and release it with the tenant frame. */
final class CheckoutFinancialCaller implements CallerContext
{
    /** @var \WeakMap<ContextState, Caller> */
    private readonly \WeakMap $callers;

    public function __construct(private readonly CallerContext $inner, private readonly TenantRuntime $tenant)
    {
        $this->callers = new \WeakMap;
    }

    public function run(Closure $operation): mixed
    {
        $seller = config('edufy-billing-host.execution.callback_seller') ?? config('edufy-billing-host.default_seller_ref');
        $selection = EdufyExecutionReadiness::sellerSelection($seller);
        return $this->tenant->run($selection, new Purpose('billing:checkout'), function (ContextState $frame) use ($operation) {
            $this->callers[$frame] = $this->inner->current();
            try {
                return $operation();
            } finally {
                unset($this->callers[$frame]);
            }
        });
    }

    public function current(): Caller
    {
        return $this->callers[$this->tenant->current()] ?? $this->inner->current();
    }

    public function relayCaller(): Caller
    {
        if (!is_callable([$this->inner, 'relayCaller'])) {
            throw new LogicException('A financial relay caller is required.');
        }
        return $this->inner->relayCaller();
    }
}
