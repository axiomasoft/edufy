<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Fiscal;

use Billing\Domain\Tax\TaxComputationInput;
use Billium\Contracts\Data\Money;
use Billium\Documents\Contracts\LegalDocumentQueries;
use Billium\Documents\Data\DocumentScope;
use Billium\Documents\Data\LegalDocumentView;
use Billium\Documents\Enums\LegalDocumentStatus;
use Billium\Execution\Contracts\Fiscal\FiscalOrchestrator;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\Fiscal\FiscalPolicyConfig;
use Billium\Execution\Data\Fiscal\FiscalPolicyRecord;
use Billium\Execution\Enums\Fiscal\FiscalCallbackTrustStrategy;
use Billium\Execution\Enums\Fiscal\FiscalOperationKind;
use Billium\Execution\Enums\Fiscal\FiscalRoute;
use DomainException;

final readonly class EdufyFiscalPolicySelector
{
    public function __construct(private LegalDocumentQueries $documents) {}

    public function select(string $segment, string $method, string $cashRegister = 'yookassa'): FiscalRoute
    {
        if (in_array($segment, ['b2g', 'b2b'], true) && $method === 'bank_transfer') {
            return FiscalRoute::None;
        }
        if ($segment !== 'b2c' || ! in_array($method, ['bank_card', 'card', 'sbp'], true)) {
            throw new DomainException('Unknown fiscal policy for payment');
        }

        return match ($cashRegister) {
            'yookassa' => FiscalRoute::PspPassthrough,
            'atol' => FiscalRoute::FiscalDriver,
            default => throw new DomainException('Unknown cash register'),
        };
    }

    public function configure(FiscalOrchestrator $orchestrator, ExecutionScope $scope,
        string $profile, FiscalOperationKind $operation, string $segment, string $method,
        string $cashRegister = 'yookassa'): FiscalPolicyRecord
    {
        $route = $this->select($segment, $method, $cashRegister);
        $driver = $route === FiscalRoute::None ? null : $cashRegister;

        return $orchestrator->configurePolicy(new FiscalPolicyConfig(
            $scope, $profile, $operation, $driver !== null, $route, $driver,
            match ($driver) {
                'atol' => 'atol.v5', 'yookassa' => 'yookassa.v1', default => null
            },
            $driver === 'atol' ? FiscalCallbackTrustStrategy::HmacSignature : null,
        ));
    }

    public function requireActive(ExecutionScope $scope, string $profile, FiscalOperationKind $operation, FiscalRoute $route): void
    {
        $policy = app(FiscalOrchestrator::class)->activePolicy($scope, $profile, $operation);
        if ($policy === null || $policy->fiscalRoute !== $route || $policy->receiptRequired !== ($route !== FiscalRoute::None)) {
            throw new DomainException('Payment differs from the active fiscal policy');
        }
    }

    public function document(ExecutionScope $scope, string $documentRef, Money $amount): LegalDocumentView
    {
        $document = $this->documents->find(new DocumentScope($scope->sellerRef, $scope->environment), $documentRef);
        if ($document === null || $document->status !== LegalDocumentStatus::Issued || $document->currency !== 'RUB'
            || $amount->currency->code !== $document->currency || $amount->minor !== $document->totalMinor) {
            throw new DomainException('Issued document does not cover the payment amount');
        }

        return $document;
    }

    /** Build FFD lines from the issued invoice or the refund's frozen credit note. */
    public function receipt(LegalDocumentView $document): array
    {
        $tax = array_column($document->taxSnapshot['lines'] ?? [], null, 'lineRef');
        $items = [];
        $total = '0';
        foreach ($document->linesSnapshot as $line) {
            $snapshot = $tax[$line['lineRef']] ?? throw new DomainException('Missing frozen tax line');
            $gross = (string) $snapshot['grossMinor'];
            $quantity = (string) $line['quantity'];
            if (! ctype_digit($gross) || ! preg_match('/\A\d+(?:\.\d+)?\z/', $quantity) || bccomp($quantity, '0', 12) <= 0) {
                throw new DomainException('Invalid receipt line amount or quantity');
            }
            $value = bcround(bcdiv(bcdiv($gross, '100', 2), $quantity, 12), 2);
            if (bccomp(bcround(bcmul($value, $quantity, 12), 2), bcdiv($gross, '100', 2), 2) !== 0) {
                throw new DomainException('Line price cannot represent the frozen gross amount exactly');
            }
            $total = bcadd($total, $gross, 0);
            $code = match ($snapshot['taxCode']) {
                'RU_VAT_0' => 2, 'RU_VAT_10' => 3, 'RU_VAT_22' => 11, 'RU_VAT_20' => 4, 'RU_USN_VAT_5' => 7, 'RU_USN_VAT_7' => 8,
                'RU_EXEMPT_EDU_ART_149_2_14', 'RU_EXEMPT_USN_ART_145', 'RU_EXEMPT_USN_ART_145_EXEMPT', 'RU_EXEMPT_INDIVIDUAL', 'RU_EXEMPT_NPD_422_FZ' => 1,
                default => throw new DomainException('Unsupported frozen VAT code'),
            };
            $items[] = ['description' => mb_substr(($line['description'] ?? '') ?: $line['componentRef'], 0, 128),
                'quantity' => $quantity, 'amount' => ['value' => $value, 'currency' => 'RUB'], 'vat_code' => $code,
                'measure' => 'piece', 'payment_mode' => 'full_payment',
                'payment_subject' => $line['paymentSubject'] ?? (in_array(TaxComputationInput::categoryForComponent($line['componentRef']), ['physical_goods', 'reduced_vat_goods', 'zero_rated_export'], true) ? 'commodity' : 'service')];
        }
        $email = $document->buyerSnapshot['email'] ?? null;
        if (! $items || (string) $document->totalMinor !== $total || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Incomplete fiscal receipt');
        }

        return ['customer' => ['email' => $email], 'items' => $items];
    }
}
