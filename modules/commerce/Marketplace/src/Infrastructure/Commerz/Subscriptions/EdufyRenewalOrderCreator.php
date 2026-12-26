<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Subscriptions;

use Billing\Contracts\CommerceFulfillmentPort;
use Commerz\Subscriptions\Billing\Contracts\BillingSchedule;
use Commerz\Subscriptions\Billing\Data\BillingCycle;
use Commerz\Subscriptions\Billing\Data\BillingCycleId;
use Commerz\Subscriptions\Billing\Data\BillingRunReport;
use Commerz\Subscriptions\Billing\Enums\BillingCycleStatus;
use Commerz\Subscriptions\Billing\Internal\DatabaseBillingSchedule;
use Commerz\Subscriptions\Lifecycle\Contracts\SubscriptionContracts;
use Commerz\Subscriptions\Lifecycle\Data\SubscriptionContractId;
use Commerz\Subscriptions\Renewals\Contracts\RenewalOrderCreator;
use Commerz\Subscriptions\Renewals\Data\PlaceRenewalOrder;
use Commerz\Subscriptions\Renewals\Data\RenewalOrderResult;
use Commerz\Subscriptions\Renewals\Internal\DatabaseRenewalOrders;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

final class EdufyRenewalOrderCreator implements BillingSchedule, RenewalOrderCreator
{
    public function __construct(
        private readonly DatabaseBillingSchedule $schedule,
        private readonly DatabaseRenewalOrders $orders,
        private readonly SubscriptionContracts $contracts,
        private readonly CommerceFulfillmentPort $billing,
        private readonly RenewalConsent $consent,
    ) {}

    public function processCycle(BillingCycleId|string $cycleId): BillingCycle
    {
        $cycle = $this->get($cycleId);
        $contract = $this->contracts->get($cycle->contractId);
        $customer = (string) $contract->customer;
        $method = $contract->paymentMethodRef;
        // Collection checks live authority outside Sales' locked billing-cycle transaction.
        $allowed = $method !== null && $this->billing->checkRenewalConsent($customer, $method);

        return $this->consent->forCycle($cycle->id->value, $customer, $method, $allowed,
            fn () => $this->schedule->processCycle($cycleId));
    }

    public function placeRenewalOrder(PlaceRenewalOrder $command): RenewalOrderResult
    {
        $customer = (string) $command->customer;
        $method = $command->paymentMethodRef;
        $allowed = $this->consent->decision($command->cycleId->value, $customer, $method);
        if ($allowed === null && $method !== null && array_all(DB::getConnections(), static fn ($db) => $db->transactionLevel() === 0)) {
            $allowed = $this->billing->checkRenewalConsent($customer, $method);
        }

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
