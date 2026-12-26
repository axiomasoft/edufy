<?php

declare(strict_types=1);

namespace Billing\Application\Payments;

use Billing\Contracts\PaymentRegistrarPort;
use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Enums\PaymentStatus;
use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Infrastructure\Payments\PaymentProviderManager;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use LogicException;

final readonly class RegisterPayment implements PaymentRegistrarPort
{
    public function __construct(
        private PaymentProviderManager|false|null $providers = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(
        string $invoiceId,
        PaymentProvider $provider,
        ?string $externalId = null,
        ?string $actorId = null,
        bool $autoTopup = false,
    ): string {
        RuntimeOwnerAdmission::requireFor('commerce.application.payments.registerpayment.execute', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($invoiceId, $provider, $externalId, $autoTopup): string {
            $invoice = Invoice::query()->findOrFail($invoiceId);
            $customerType = $invoice->getAttribute('customer_type');
            $customerId = $invoice->getAttribute('customer_id');
            $amount = $invoice->getAttribute('amount');
            $currency = $invoice->getAttribute('currency');

            if (! is_string($customerType) || ! is_string($customerId) || ! is_string($amount) || ! is_string($currency)) {
                throw new LogicException('Invoice customer and amount are required.');
            }

            if ($externalId === null && in_array($provider, [PaymentProvider::Manual, PaymentProvider::BankTransfer], true)) {
                $created = RuntimeOwnerAdmission::resolveCollaborator($this->providers, PaymentProviderManager::class)->createPayment(
                    invoiceId: $invoiceId,
                    amount: $amount,
                    currency: $currency,
                );
                $externalId = $created['external_id'];
            }

            $payment = Payment::query()->create([
                'invoice_id' => $invoiceId,
                'customer_type' => $customerType,
                'customer_id' => $customerId,
                'provider' => $provider->value,
                'external_id' => $externalId,
                'amount' => $amount,
                'currency' => $currency,
                'status' => PaymentStatus::Pending->value,
                'fiscal_receipt' => $autoTopup ? ['_auto_topup' => true] : null,
            ]);

            $paymentId = $payment->getKey();
            if (! is_string($paymentId)) {
                throw new LogicException('Payment identifier must be a UUID string.');
            }

            return $paymentId;
        });
    }

    public function executeForSchool(
        string $schoolId,
        string $amount,
        PaymentProvider $provider,
        ?string $invoiceId = null,
        ?string $externalId = null,
    ): string {
        RuntimeOwnerAdmission::requireFor('commerce.application.payments.registerpayment.executeForSchool', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($schoolId, $amount, $provider, $invoiceId, $externalId): string {
            $payment = Payment::query()->create([
                'invoice_id' => $invoiceId,
                'customer_type' => LegacyMorphTypes::SCHOOL,
                'customer_id' => $schoolId,
                'provider' => $provider->value,
                'external_id' => $externalId,
                'amount' => $amount,
                'currency' => 'RUB',
                'status' => PaymentStatus::Pending->value,
            ]);

            $paymentId = $payment->getKey();
            if (! is_string($paymentId)) {
                throw new LogicException('Payment identifier must be a UUID string.');
            }

            return $paymentId;
        });
    }

    public function executeForBuyer(
        string $buyerId,
        string $customerType,
        string $amount,
        string $currency,
        ?string $externalId = null,
    ): string {
        RuntimeOwnerAdmission::requireFor('commerce.application.payments.registerpayment.executeForBuyer', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($buyerId, $customerType, $amount, $currency, $externalId): string {
            $payment = Payment::query()->create([
                'invoice_id' => null,
                'customer_type' => $customerType,
                'customer_id' => $buyerId,
                'provider' => PaymentProvider::Yookassa->value,
                'external_id' => $externalId,
                'amount' => $amount,
                'currency' => $currency,
                'status' => PaymentStatus::Pending->value,
            ]);

            $paymentId = $payment->getKey();
            if (! is_string($paymentId)) {
                throw new LogicException('Payment identifier must be a UUID string.');
            }

            return $paymentId;
        });
    }
}
