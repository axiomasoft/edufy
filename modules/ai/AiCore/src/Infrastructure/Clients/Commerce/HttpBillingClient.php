<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Commerce;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use DateTimeInterface;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;

/**
 * Consumer composition, available through explicit non-production preparation wiring only until U6 acceptance. Reuses the durable reservation and entitlement
 * clients; ledger writes are captures, never a separate consume/append call. Money stays in integer XCR minor units.
 */
final readonly class HttpBillingClient implements CommerceReservations, CreditLedgerQuery, EntitlementPort
{
    private HttpCommerceReservations $reservations;

    private HttpCreditActivity $activity;

    private HttpAgentEntitlements $entitlements;

    public function __construct(private WireClient $wire, private TenantContext $tenant, int $maxPages = 1000)
    {
        $this->reservations = new HttpCommerceReservations($wire);
        $this->activity = new HttpCreditActivity($wire, $tenant, $maxPages, consolidated: true);
        $this->entitlements = new HttpAgentEntitlements($wire, $tenant);
    }

    public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer
    {
        // School references are resolved by Commerce, never into an unscoped local account or an invented balance.
        $school = $this->school('commerce.reservations.reserve');
        if ($accountRef !== 'school:'.$school) {
            throw $this->unavailable('commerce.reservations.reserve', 'school_account_reference_required');
        }

        return $this->reservations->reserve($operationId, $accountRef, $amountMinor, $purpose, $leaseSeconds);
    }

    public function capture(string $operationId, string $reservationId, int $amountMinor): ReservationAnswer
    {
        return $this->reservations->capture($operationId, $reservationId, $amountMinor);
    }

    public function release(string $operationId, string $reservationId): ReservationAnswer
    {
        return $this->reservations->release($operationId, $reservationId);
    }

    public function renew(string $operationId, string $reservationId, int $leaseSeconds): ReservationAnswer
    {
        return $this->reservations->renew($operationId, $reservationId, $leaseSeconds);
    }

    public function status(string $reservationId): ReservationAnswer
    {
        return $this->reservations->status($reservationId);
    }

    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        return $this->entitlements->isAgentEnabled($schoolId, $agentCode);
    }

    public function resolveAccount(string $schoolId): ?string
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        $result = $this->read('commerce.credit_accounts.resolve', ['subject' => ['school_id' => $schoolId]], 'credit_accounts.resolve');
        if ($result !== null && (! is_string($result) || ! Str::isUuid($result))) {
            throw $this->unavailable('commerce.credit_accounts.resolve', 'invalid_account');
        }

        return $result;
    }

    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): iterable
    {
        return $this->activity->entriesFor($accountId, $from, $to);
    }

    public function consumeEntryId(string $accountId, string $referenceType, string $referenceId): ?string
    {
        return $this->ledger($accountId, ['type' => $referenceType, 'id' => $referenceId])['consume_entry_id'];
    }

    public function schoolHolderId(string $accountId): ?string
    {
        return $this->ledger($accountId, null)['school_holder_id'];
    }

    /** @param array{type: string, id: string}|null $reference */
    private function ledger(string $accountId, ?array $reference): array
    {
        $school = $this->school('commerce.ledger.read');
        $result = $this->read('commerce.ledger.read', [
            'account_id' => $accountId, 'from' => null, 'to' => null, 'after_seq' => 0,
            'through_seq' => null, 'limit' => 1, 'reference' => $reference,
        ], 'ledger.read');
        if (! is_array($result) || ($result['school_holder_id'] ?? null) !== $school) {
            throw $this->unavailable('commerce.ledger.read', 'school_holder_mismatch');
        }

        return $result;
    }

    private function read(string $operation, array $payload, string $purpose): mixed
    {
        $result = $this->wire->call($operation, $payload, new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'commerce', 'id' => $this->school($operation), 'purpose' => $purpose,
        ]));
        if (! $result->ok() || $result->pending() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw $this->unavailable($operation, $result->error?->value ?? 'contract_violation');
        }

        return $result->data['result'];
    }

    private function school(string $operation): string
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school') {
            throw $this->unavailable($operation, 'explicit_school_required');
        }

        return $scope->id;
    }

    private function unavailable(string $operation, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable($operation, 'commerce', $reason);
    }
}
