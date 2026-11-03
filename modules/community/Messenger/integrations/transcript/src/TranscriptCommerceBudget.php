<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenToolsPlatform\Core\Budget\Admission;
use AgenToolsPlatform\Core\Budget\AdmissionRequest;
use AgenToolsPlatform\Core\Budget\BudgetPort;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Models\InvocationRepository;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Throwable;

/** Explicit flat price per completed text request; Commerce owns reservations and capture. No local money ledger. */
final readonly class TranscriptCommerceBudget implements BudgetPort
{
    /** @param \Closure(string):ExecutionContext $context */
    public function __construct(private WireClient $commerce, private InvocationRepository $journal,
        private \Closure $context, private int $priceMinor, private int $leaseSeconds)
    {
        if ($priceMinor < 1 || $leaseSeconds < 1 || $leaseSeconds > 3600) {
            throw new \InvalidArgumentException('Explicit text price and reservation lease required');
        }
    }

    public function status(AdmissionRequest $request): Admission
    {
        $context = $this->current($request);
        $saved = $this->journal->admission($context, $request);
        if ($saved === null) {
            // No native admission yet. admit() retries the same owner operation even if a reply was lost.
            return new Admission('not_found');
        }
        if (! is_string($saved['reservation_ref'] ?? null)) {
            return $this->admit($request);
        }

        return $this->read($context, $saved['reservation_ref'], $request);
    }

    public function admit(AdmissionRequest $request): Admission
    {
        $context = $this->current($request);
        $school = substr($context->session->tenant->value, strlen('school-'));
        try {
            $result = $this->call('commerce.reservations.reserve', ['account_ref' => 'school:'.$school,
                'amount' => ['minor_units' => $this->priceMinor, 'unit' => 'credit'],
                'purpose' => 'chatom.text:'.$request->hash->value, 'lease_seconds' => $this->leaseSeconds],
                $this->operation('reserve:'.$request->operationKey->value));
            $reservation = $result['reservation_id'] ?? null;
            if (! is_string($reservation)) {
                return new Admission('unknown');
            }

            return $this->read($context, $reservation, $request);
        } catch (Throwable) {
            return new Admission('unknown');
        }
    }

    public function settle(Ref $reservation, Ref $usageEvent): void
    {
        $context = ($this->context)('chatom.intake');
        $saved = $this->journal->payment($context, $reservation, $usageEvent);
        $admission = $saved['admission'] ?? null;
        $limits = is_array($admission) ? ($admission['limits'] ?? null) : null;
        if (($saved['stage'] ?? null) !== 'complete' || ($saved['request_count'] ?? null) !== 1
            || ! is_array($limits) || ($limits['price_minor'] ?? null) !== $this->priceMinor) {
            throw new ContractViolation(ErrorCode::ManualResolutionRequired);
        }
        $answer = $this->call('commerce.reservations.capture', ['reservation_id' => $reservation->value,
            'amount' => ['minor_units' => $this->priceMinor, 'unit' => 'credit']], $this->operation('capture:'.$reservation->value));
        if (($answer['reservation_id'] ?? null) !== $reservation->value || ($answer['state'] ?? null) !== 'captured') {
            throw new ContractViolation(ErrorCode::AdmissionDenied);
        }
        ($this->context)('chatom.intake');
    }

    public function release(Ref $reservation, string $provenNotSentReason): void
    {
        $context = ($this->context)('chatom.intake');
        $saved = $this->journal->payment($context, $reservation);
        if ($provenNotSentReason === '' || ($saved['stage'] ?? null) !== 'refused'
            || ($saved['request_count'] ?? null) !== 0 || ($saved['possible_cost'] ?? true) !== false) {
            throw new ContractViolation(ErrorCode::ManualResolutionRequired);
        }
        $answer = $this->call('commerce.reservations.release', ['reservation_id' => $reservation->value],
            $this->operation('release:'.$reservation->value));
        if (($answer['state'] ?? null) !== 'released') {
            throw new ContractViolation(ErrorCode::AdmissionDenied);
        }
    }

    public function renew(Ref $reservation, UtcInstant $deadline): Admission
    {
        $context = ($this->context)('chatom.intake');
        $this->journal->payment($context, $reservation);
        $answer = $this->call('commerce.reservations.renew', ['reservation_id' => $reservation->value,
            'lease_seconds' => $this->leaseSeconds], $this->operation('renew:'.$reservation->value.':'.$deadline->value));
        if (($answer['reservation_id'] ?? null) !== $reservation->value || ! is_string($answer['lease_expires_at'] ?? null)
            || new \DateTimeImmutable($answer['lease_expires_at']) < new \DateTimeImmutable($deadline->value)) {
            return new Admission('denied');
        }

        return new Admission('admitted', $reservation, $reservation, new UtcInstant($answer['lease_expires_at']),
            'commerce.reservations.v1', ['price_minor' => $this->priceMinor]);
    }

    private function current(AdmissionRequest $request): ExecutionContext
    {
        $context = ($this->context)('chatom.intake');
        $context->session->tenant->assertSame($request->operationKey->tenant);
        if (($request->content['purpose'] ?? null) !== 'chatom.intake'
            || ($request->content['actor_ref'] ?? null) !== $context->identity->actorRef->toArray()
            || ! str_starts_with($context->session->tenant->value, 'school-')) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }

        return $context;
    }

    private function read(ExecutionContext $context, string $reservation, AdmissionRequest $request): Admission
    {
        $answer = $this->call('commerce.reservations.status', ['reservation_id' => $reservation], CallContext::uuid());
        $this->current($request);
        if (($answer['reservation_id'] ?? null) !== $reservation || ($answer['state'] ?? null) !== 'reserved'
            || ! is_string($answer['lease_expires_at'] ?? null)) {
            return new Admission('denied');
        }
        $ref = new Ref($context->session->tenant, $reservation);

        return new Admission('admitted', $ref, $ref, new UtcInstant($answer['lease_expires_at']),
            'commerce.reservations.v1', ['price_minor' => $this->priceMinor]);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function call(string $operation, array $payload, string $key): array
    {
        $result = $this->commerce->call($operation, $payload, new CallContext(operationId: $key,
            correlationId: CallContext::uuid(), scope: ['type' => 'platform', 'owner' => 'commerce', 'id' => null,
                'purpose' => substr($operation, strlen('commerce.'))]));
        $answer = is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! $result->ok() || $result->pending() || ! is_array($answer)) {
            throw new ContractViolation(ErrorCode::AdmissionDenied);
        }
        $values = [];
        foreach ($answer as $name => $value) {
            if (! is_string($name)) {
                throw new ContractViolation(ErrorCode::AdmissionDenied);
            }
            $values[$name] = $value;
        }

        return $values;
    }

    private function operation(string $key): string
    {
        $hex = hash('sha256', 'edufy.chatom.budget.v1:'.$key);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-7'.substr($hex, 13, 3).'-8'.substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }
}
