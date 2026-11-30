<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Subscriptions;

use Billing\Contracts\CommerceFulfillmentPort;
use Commerz\Subscriptions\Billing\Contracts\BillingSchedule;
use Commerz\Subscriptions\Billing\Data\{BillingCycle, BillingCycleId, BillingRunReport};
use Commerz\Subscriptions\Billing\Enums\BillingCycleStatus;
use Commerz\Subscriptions\Billing\Internal\DatabaseBillingSchedule;
use Commerz\Subscriptions\Lifecycle\Contracts\SubscriptionContracts;
use Commerz\Subscriptions\Lifecycle\Data\SubscriptionContractId;
use Commerz\Subscriptions\Renewals\Contracts\RenewalOrderCreator;
use Commerz\Subscriptions\Renewals\Data\{PlaceRenewalOrder, RenewalOrderResult};
use Commerz\Subscriptions\Renewals\Internal\DatabaseRenewalOrders;
use DateTimeImmutable;

final class EdufyRenewalOrderCreator implements RenewalOrderCreator, BillingSchedule
{
    private ?array $consent = null;

    public function __construct(
        private readonly DatabaseBillingSchedule $schedule,
        private readonly DatabaseRenewalOrders $orders,
        private readonly SubscriptionContracts $contracts,
        private readonly CommerceFulfillmentPort $billing,
    ) {}

    public function processCycle(BillingCycleId|string $cycleId): BillingCycle
    {
        $cycle = $this->get($cycleId);
        $contract = $this->contracts->get($cycle->contractId);
        $customer = (string) $contract->customer;
        $method = $contract->paymentMethodRef;
        // Collection checks live authority outside Sales' locked billing-cycle transaction.
        $this->consent = [$cycle->id->value, $customer, $method, $method !== null && $this->billing->checkRenewalConsent($customer, $method)];
        try {
            return $this->schedule->processCycle($cycleId);
        } finally {
            $this->consent = null;
        }
    }

    public function placeRenewalOrder(PlaceRenewalOrder $command): RenewalOrderResult
    {
        $customer = (string) $command->customer;
        $method = $command->paymentMethodRef;
        $allowed = $this->consent === null
            ? $method !== null && $this->billing->checkRenewalConsent($customer, $method)
            : $this->consent === [$command->cycleId->value, $customer, $method, true];
        return $allowed ? $this->orders->placeRenewalOrder($command) : RenewalOrderResult::failed('renewal_consent_required');
    }

    public function processDue(?int $limit = null): BillingRunReport
    {
        $cycles = array_map(fn ($cycle) => $this->processCycle($cycle->id), $this->dueCycles(limit: $limit));
        $count = static fn ($status) => count(array_filter($cycles, static fn ($cycle) => $cycle->status === $status));
        return new BillingRunReport(count($cycles), $count(BillingCycleStatus::Billed), $count(BillingCycleStatus::Retrying),
            $count(BillingCycleStatus::Failed) + $count(BillingCycleStatus::Canceled), $cycles);
    }

    public function find(BillingCycleId|string $id): ?BillingCycle
    {
        return $this->schedule->find($id);
    }

    public function get(BillingCycleId|string $id): BillingCycle
    {
        return $this->schedule->get($id);
    }

    public function forContract(SubscriptionContractId|string $contractId): array
    {
        return $this->schedule->forContract($contractId);
    }

    public function dueCycles(?DateTimeImmutable $asOf = null, ?int $limit = null): array
    {
        return $this->schedule->dueCycles($asOf, $limit);
    }
}
