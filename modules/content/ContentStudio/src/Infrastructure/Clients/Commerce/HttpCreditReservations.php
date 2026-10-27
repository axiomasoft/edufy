<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Clients\Commerce;

use ContentStudio\Application\Ports\Commerce\CreditGateSubject;
use ContentStudio\Application\Ports\Commerce\CreditReservationRelease;
use ContentStudio\Application\Ports\Commerce\CreditReservations;
use ContentStudio\Application\Ports\Commerce\GateDecision;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Prepared consumer; the opt-in generation intent supplies durable context. Production awaits ACCEPT.
 * The caller persists the intent and operation ID before IO, and reuses this context on reconciliation.
 * Commerce admits platform commands; the checked school stays bound through its school:<id> account reference.
 */
final readonly class HttpCreditReservations implements CreditReservationRelease, CreditReservations
{
    private const string OPERATION = 'commerce.reservations.reserve';

    public function __construct(
        private WireClient $client,
        private TenantContext $tenant,
        private CallContext $context,
        private int $leaseSeconds = 300,
    ) {}

    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision
    {
        $key = $this->tenant->key();
        $scope = $this->context->scope;
        if ($key->type !== 'school' || $subject->schoolId !== $key->id || $subject->userId !== null
            || ($scope['type'] ?? null) !== 'school' || ($scope['id'] ?? null) !== $key->id
            || ($scope['owner'] ?? null) !== 'commerce' || ($scope['purpose'] ?? null) !== 'reservations.reserve'
            || $this->context->actorCredential === null || trim($this->context->actorCredential) === '') {
            throw $this->unavailable('forbidden:not_applied');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Commerce reservation IO requires no caller transaction.');
        }
        if (trim($agentCode) === '' || strlen($agentCode) > 255 || $this->leaseSeconds < 0
            || preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D', $estimate) !== 1) {
            throw $this->unavailable('invalid:not_applied');
        }
        // One credit is exactly 10000 minor units. Never round, cast through float, or overflow an integer.
        $minor = bcmul($estimate, '10000', 0);
        if (bccomp($minor, '0', 0) <= 0 || bccomp($minor, (string) PHP_INT_MAX, 0) > 0) {
            throw $this->unavailable('invalid:not_applied');
        }
        $result = $this->client->call(self::OPERATION, [
            'account_ref' => 'school:'.$subject->schoolId,
            'amount' => ['minor_units' => (int) $minor, 'unit' => 'credit'],
            'purpose' => $agentCode,
            'lease_seconds' => $this->leaseSeconds,
        ], new CallContext(
            operationId: $this->context->operationId,
            correlationId: $this->context->correlationId,
            scope: ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.reserve'],
            actorCredential: $this->context->actorCredential,
            causationId: $this->context->causationId,
            expectedRevision: $this->context->expectedRevision,
            reason: $this->context->reason,
        ));
        if ($result->ok() && ! $result->pending()) {
            $reservation = $result->data['result'];

            // The owner returns a reservation handle, not the resolved credit account ID.
            return GateDecision::reserved(null, $reservation['reservation_id'], $reservation['lease_expires_at']);
        }
        if ($result->outcome === Outcome::NotApplied && ! $result->retryable) {
            foreach ($result->details as $detail) {
                $reason = match ([$result->error, $detail['reason'] ?? null]) {
                    [ErrorCode::NotFound, 'commerce.account_not_found'] => 'no_account',
                    [ErrorCode::Conflict, 'commerce.insufficient_credits'] => 'insufficient_credits',
                    [ErrorCode::Conflict, 'commerce.overdue_invoice'] => 'overdue_invoice',
                    default => null,
                };
                if ($reason !== null) {
                    return GateDecision::denied($reason);
                }
            }
        }

        // Unknown is neither a denial nor authority to release. No retries or settlement IO here.
        throw $this->unavailable(($result->error?->value ?? 'incomplete_reply').':'.$result->outcome->value);
    }

    public function release(CreditGateSubject $subject, string $reservationId): void
    {
        $operation = 'commerce.reservations.release';
        $key = $this->tenant->key();
        $scope = $this->context->scope;
        if ($key->type !== 'school' || $subject->schoolId !== $key->id || $subject->userId !== null
            || ($scope['type'] ?? null) !== 'school' || ($scope['id'] ?? null) !== $key->id
            || ($scope['owner'] ?? null) !== 'commerce' || ($scope['purpose'] ?? null) !== 'reservations.release'
            || $this->context->actorCredential === null || trim($this->context->actorCredential) === '') {
            throw $this->unavailable('forbidden:not_applied', $operation);
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Commerce reservation IO requires no caller transaction.');
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $reservationId) !== 1) {
            throw $this->unavailable('invalid:not_applied', $operation);
        }
        $result = $this->client->call($operation, ['reservation_id' => $reservationId], new CallContext(
            operationId: $this->context->operationId, correlationId: $this->context->correlationId,
            scope: ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.release'],
            actorCredential: $this->context->actorCredential, causationId: $this->context->causationId,
            expectedRevision: $this->context->expectedRevision, reason: $this->context->reason,
        ));
        if ($result->ok() && ! $result->pending()
            && ($result->data['result']['reservation_id'] ?? null) === $reservationId
            && ($result->data['result']['state'] ?? null) === 'released') {
            return;
        }

        throw $this->unavailable(($result->error?->value ?? 'incomplete_reply').':'.$result->outcome->value, $operation);
    }

    private function unavailable(string $reason, string $operation = self::OPERATION): CapabilityUnavailable
    {
        return new CapabilityUnavailable($operation, 'commerce', 'wire:'.$reason);
    }
}
