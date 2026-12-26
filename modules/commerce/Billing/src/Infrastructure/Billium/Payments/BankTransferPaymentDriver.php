<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Payments;

use Billing\Infrastructure\Billium\Fiscal\EdufyFiscalPolicySelector;
use Billium\Contracts\Data\Money;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Execution\Contracts\AttemptWorker;
use Billium\Execution\Contracts\EvidenceReducer;
use Billium\Execution\Contracts\ExecutionStore;
use Billium\Execution\Contracts\MerchantRegistry;
use Billium\Execution\Contracts\PaymentDriver;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\DriverRequest;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\InventoryPage;
use Billium\Execution\Data\LookupRequest;
use Billium\Execution\Data\MaterialSnapshot;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\ProviderEvidence;
use Billium\Execution\Data\ProviderLookupResult;
use Billium\Execution\Data\ResolvedCredentials;
use Billium\Execution\Enums\AttemptState;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Enums\Fiscal\FiscalOperationKind;
use Billium\Execution\Enums\Fiscal\FiscalRoute;
use Billium\Execution\Enums\ProviderLookupState;
use Billium\Execution\Internal\Authority\AuthorityClaims;
use Billium\Execution\Internal\Identity\PaymentIdentity;
use DateTimeImmutable;
use DomainException;

final readonly class BankTransferPaymentDriver implements PaymentDriver
{
    public function __construct(private EdufyMerchantCredentials $authority, private EdufyFiscalPolicySelector $fiscal) {}

    public function contractVersion(): string
    {
        return 'bank_transfer.v1';
    }

    public function execute(DriverRequest $driverRequest): ProviderLookupResult
    {
        EdufyDispatchEgress::assertTx0();
        $r = $driverRequest;
        if ($r->binding->driverContractVersion !== $this->contractVersion() || $r->credentials->purpose !== 'new'
            || $r->credentials->merchantAccountRef !== $r->binding->merchantAccountRef || $r->credentials->expiresAt <= new DateTimeImmutable) {
            throw new DomainException('Invalid bank dispatch credentials');
        }
        $plan = $this->authority->claims('payment', [$r->binding, $r->permit->operationRef]);
        if ($this->fiscal->select($plan['segment'], $plan['method']) !== FiscalRoute::None) {
            throw new DomainException('Bank transfer requires a business invoice');
        }
        $this->fiscal->requireActive($r->binding->scope, $r->binding->executionProfile, FiscalOperationKind::Charge, FiscalRoute::None);
        $invoice = $this->fiscal->document($r->binding->scope, $plan['legalDocumentRef'], $r->amount);
        $payload = ['operation' => $r->permit->operationRef, 'reference' => $r->providerReference,
            'binding' => AuthorityClaims::bindingDigest($r->binding), 'invoice_number' => $invoice->legalNumber,
            'amount' => $r->amount->toWire(), 'status' => 'pending'];
        $evidence = $this->authority->evidence($r->binding->scope, 'bank_transfer', $r->binding->merchantAccountRef,
            'invoice:'.hash('sha256', $r->providerReference), $payload);

        return new ProviderLookupResult(ProviderLookupState::Pending, $evidence, $this->normalize($evidence, $r->capabilities), null, null, null);
    }

    public function authorize(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->unsupported();
    }

    public function capture(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->unsupported();
    }

    public function voidAuthorization(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->unsupported();
    }

    public function refund(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->unsupported();
    }

    private function unsupported(): ProviderLookupResult
    {
        EdufyDispatchEgress::assertTx0();

        return new ProviderLookupResult(ProviderLookupState::Unsupported, null, null, null, 'manual_bank_operation_required', null);
    }

    public function reconcile(ExecutionScope $scope, string $operationRef): bool
    {
        EdufyDispatchEgress::assertTx0();
        $caller = app(CallerContext::class)->current();
        if ($caller->sellerRef !== $scope->sellerRef || $caller->installationRef !== $scope->installationRef || $caller->environment !== $scope->environment
            || ! in_array($scope->intentOwnerNamespace, $caller->intentOwnerNamespaces, true)
            || ! in_array('commerce.payments.reconcile', $caller->permissions, true)) {
            throw new DomainException('Bank reconciliation requires a scoped financial grant');
        }
        $store = app(ExecutionStore::class);
        $op = $store->operation($scope, $operationRef);
        $attempt = $store->attemptForOperation($scope, $operationRef);
        if (! $attempt || $op?->binding->driverId !== 'bank_transfer' || $op->kind !== EffectKind::Charge) {
            throw new DomainException('Unknown bank transfer attempt');
        }
        if ($attempt->state === AttemptState::Succeeded) {
            return true;
        }
        $merchant = $store->merchantRevision($scope, $op->binding->merchantRevisionRef);
        $result = $this->lookup(new LookupRequest($op->binding, $operationRef, $attempt->providerReference, null,
            $this->authority->resolve($merchant, 'lookup')));
        if (! $result->evidence) {
            return false;
        }
        $work = 'provider-work:'.substr(PaymentIdentity::digest(['scope' => get_object_vars($scope),
            'handler' => $this->contractVersion(), 'evidenceRef' => $result->evidence->evidenceRef]), 7);
        if (! $store->providerWork($work)) {
            app(AttemptWorker::class)->recover($scope, $attempt->attemptRef, 'bank-reconcile', new DateTimeImmutable('+1 minute'))->orThrow();
        }
        if (! $store->providerWork($work)) {
            return false;
        }
        app(EvidenceReducer::class)->reduce($work);

        return $store->attempt($scope, $attempt->attemptRef)?->state === AttemptState::Succeeded;
    }

    public function lookup(LookupRequest $lookupRequest): ProviderLookupResult
    {
        EdufyDispatchEgress::assertTx0();
        $r = $lookupRequest;
        $store = app(ExecutionStore::class);
        $operation = $store->operation($r->binding->scope, $r->operationRef);
        $attempt = $store->attemptForOperation($r->binding->scope, $r->operationRef);
        if ($operation === null || $operation->binding != $r->binding || $operation->kind !== EffectKind::Charge
            || $attempt?->providerReference !== $r->providerReference || $r->credentials->purpose !== 'lookup'
            || $r->credentials->expiresAt <= new DateTimeImmutable || $r->credentials->merchantAccountRef !== $r->binding->merchantAccountRef) {
            return YooKassaPaymentDriver::unknown('bank_operation_unmatched');
        }
        $merchant = $store->merchantRevision($r->binding->scope, $r->binding->merchantRevisionRef);
        $cap = app(MerchantRegistry::class)->capabilities($merchant->capabilitySnapshotRef);
        $plan = $this->authority->claims('payment', [$r->binding, $r->operationRef]);
        $document = $this->fiscal->document($r->binding->scope, $plan['legalDocumentRef'], $operation->requested);
        try {
            $statement = $this->authority->claims('bank-statement', [$merchant->scope, $merchant->merchantAccountRef, $document->legalNumber]);
        } catch (ProblemException) {
            return YooKassaPaymentDriver::unknown('authenticated_statement_unavailable');
        }
        $bytes = base64_decode($statement['contentBase64'], true);
        if ($bytes === false) {
            throw new DomainException('Invalid signed bank statement');
        }
        $rows = (new BankStatementImporter)->parse($bytes);
        $matches = [];
        foreach ($rows as $row) {
            if ($row['ПолучательСчет'] !== $merchant->policy->settlementAccountRef || $row['ПлательщикИНН'] !== ($document->buyerSnapshot['taxId'] ?? null)
                || ! preg_match('/(?<![\pL\pN-])'.preg_quote($document->legalNumber, '/').'(?![\pL\pN-])/u', $row['НазначениеПлатежа'])
                || $row['amount'] != $operation->requested || $statement['documentId'] !== $row['documentId']) {
                continue;
            }
            $event = hash('sha256', EdufyMerchantCredentials::json([$row['documentId'], $row['ПлательщикИНН'], $row['amount']->minor]));
            $matches[$event] = ['operation' => $r->operationRef, 'reference' => $r->providerReference,
                'binding' => AuthorityClaims::bindingDigest($r->binding), 'invoice_number' => $document->legalNumber,
                'amount' => $row['amount']->toWire(), 'status' => 'succeeded', 'bank_statement_doc_id' => $event];
        }
        if (count($matches) !== 1) {
            return YooKassaPaymentDriver::unknown('bank_statement_unmatched');
        }
        $event = array_key_first($matches);
        $evidence = $this->authority->evidence($r->binding->scope, 'bank_transfer', $merchant->merchantAccountRef, $event, $matches[$event]);

        return new ProviderLookupResult(ProviderLookupState::Found, $evidence, $this->normalize($evidence, $cap), null, null, null);
    }

    public function inventory(MerchantRevision $merchantRevision, ResolvedCredentials $resolvedCredentials, DateTimeImmutable $from, ?string $cursor): InventoryPage
    {
        EdufyDispatchEgress::assertTx0();

        // A single account statement cannot attest completeness across all statement files.
        return new InventoryPage([], null, null, false, $merchantRevision->merchantAccountRef, $merchantRevision->policy->continuityEvidenceRef);
    }

    public function normalize(ProviderEvidence $providerEvidence, CapabilitySnapshot $capabilitySnapshot): MaterialSnapshot
    {
        $p = $this->authority->verified($providerEvidence, 'bank_transfer', $capabilitySnapshot->merchantAccountRef);
        $amount = Money::fromWire($p['amount']);
        $zero = new Money(0, $amount->currency);
        $posted = $p['status'] === 'succeeded';
        $id = $p['bank_statement_doc_id'] ?? null;

        return new MaterialSnapshot($p['operation'], EffectKind::Charge, $providerEvidence->merchantAccountRef, $amount->currency->code,
            $posted ? $amount : $zero, $posted ? $amount : $zero, $zero, $zero, $p['status'], null,
            $id, $providerEvidence->payloadDigest, [$providerEvidence->evidenceRef], $providerEvidence->receivedAt,
            $id, $p['binding'], $p['reference'], $posted ? $amount : null);
    }
}

final class BankStatementImporter
{
    /** Read the entire file before admitting any credit. A debit or an unposted instruction is never settlement. */
    public function parse(string $bytes): array
    {
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1251');
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($bytes));
        if (ltrim(array_shift($lines), "\xEF\xBB\xBF") !== '1CClientBankExchange' || array_pop($lines) !== 'КонецФайла') {
            throw new DomainException('Incomplete 1CClientBankExchange file');
        }
        $records = [];
        $row = null;
        foreach ($lines as $line) {
            [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
            if ($key === 'СекцияДокумент') {
                if ($row !== null) {
                    throw new DomainException('Unclosed bank document');
                }
                $row = ['type' => $value];
            } elseif ($key === 'КонецДокумента') {
                if ($row === null) {
                    throw new DomainException('Malformed bank document');
                }
                if (($row['ДатаПоступило'] ?? '') !== '' && $row['type'] === 'Платежное поручение') {
                    foreach (['Номер', 'Дата', 'Сумма', 'ПлательщикИНН', 'ПолучательСчет', 'НазначениеПлатежа'] as $field) {
                        if (($row[$field] ?? '') === '') {
                            throw new DomainException('Incomplete posted bank transfer');
                        }
                    }
                    $row['amount'] = Money::parse(str_replace(',', '.', $row['Сумма']), 'RUB');
                    $row['documentId'] = $row['ДокументИдентификатор'] ?? $row['Дата'].'/'.$row['Номер'];
                    $records[] = $row;
                }
                $row = null;
            } elseif ($row !== null && $key !== '') {
                if (array_key_exists($key, $row)) {
                    throw new DomainException('Ambiguous bank document field');
                }
                $row[$key] = $value;
            }
        }
        if ($row !== null) {
            throw new DomainException('Truncated bank document');
        }

        return $records;
    }
}
