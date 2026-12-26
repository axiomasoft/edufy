<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Payments;

use Billium\Contracts\Data\Money;
use Billium\Contracts\Enums\ProblemCode;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Execution\Contracts\AdapterQualification;
use Billium\Execution\Contracts\ExecutionOriginResolver;
use Billium\Execution\Contracts\ExecutionReadiness;
use Billium\Execution\Contracts\WriterAdmission;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\DispatchRequest;
use Billium\Execution\Data\DispatchTicket;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\FrozenBinding;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\OriginDecision;
use Billium\Execution\Enums\EffectKind;
use DateTimeImmutable;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;

final readonly class EdufyExecutionReadiness implements AdapterQualification, ExecutionOriginResolver, ExecutionReadiness, WriterAdmission
{
    public function __construct(private EdufyMerchantCredentials $authority) {}

    public static function sellerSelection(string $seller): Selection
    {
        $profile = new ProfileRef('laravel-scoped', 1);
        if ($seller === config('edufy-billing-host.default_seller_ref')) {
            return Selection::central($profile);
        }
        if (preg_match('/\Aseller:(school|ministry):(.+)\z/', $seller, $parts)) {
            return Selection::tenant(new IsolationIdentity($parts[1], $parts[2]), $profile);
        }
        throw new \LogicException('Unrecognized financial seller');
    }

    public function assertConfigured(string $releaseEvidenceRef, string $retentionPolicyRef): void
    {
        $this->authority->claims('release', [config('billium.installation_ref'), config('edufy-billing-host.environment'),
            $releaseEvidenceRef, $retentionPolicyRef]);
        $this->authority->key('dispatch');
    }

    public function assertReady(FrozenBinding $binding, EffectKind $kind, Money $amount, string $releaseEvidenceRef, string $retentionPolicyRef): void
    {
        $this->assertConfigured($releaseEvidenceRef, $retentionPolicyRef);
        $this->authority->claims('readiness', [$releaseEvidenceRef, $retentionPolicyRef, $binding, $kind, $amount->currency->code]);
    }

    public function resolve(ExecutionScope $scope, string $operationRef, string $businessIntentRef): OriginDecision
    {
        $origin = $this->authority->claims('origin', [$scope, $operationRef, $businessIntentRef]);

        return new OriginDecision($scope, $operationRef, $businessIntentRef, $origin['sourceContext'],
            $origin['executionProfile'], $origin['routingEpoch'], $origin['authorizationRef'], $origin['basisDigest'],
            $origin['policyVersion'], $origin['periodRef']);
    }

    public function ticket(DispatchRequest $request): DispatchTicket
    {
        $lease = $this->authority->claims('writer', [$request]);
        $nonce = bin2hex(random_bytes(16));
        $issued = new DateTimeImmutable;
        $expires = min($issued->modify('+30 seconds'), new DateTimeImmutable('@'.$lease['expiresAt']));
        $fields = ['ticketRef' => 'dispatch:'.$nonce, 'claims' => $request, 'issuerRef' => $lease['issuerRef'],
            'issuedAt' => $issued, 'expiresAt' => $expires, 'nonce' => $nonce, 'egressFenceRef' => $lease['egressFenceRef']];

        return new DispatchTicket(...($fields + ['signatureDigest' => $this->signature($fields)]));
    }

    /** WriterAdmission and AdapterQualification both name their verification method verify(). */
    public function verify(DispatchTicket|MerchantRevision $ticket, DispatchRequest|CapabilitySnapshot $request, ?EffectKind $kind = null): void
    {
        if ($ticket instanceof MerchantRevision && $request instanceof CapabilitySnapshot && $kind !== null) {
            $request->requireEffect($kind, $ticket->currencyCodes[0], $ticket->scope->environment === 'live');
            if ($ticket->capabilityDigest !== $request->digest || $ticket->merchantAccountRef !== $request->merchantAccountRef
                || $ticket->driverContractVersion !== $request->driverContractVersion || $ticket->driverId !== $request->driverId) {
                throw new ProblemException(ProblemCode::AuthDenied, 'Foreign adapter qualification');
            }
            $this->authority->claims('qualification', [$ticket, $request, $kind]);

            return;
        }
        if (! $ticket instanceof DispatchTicket || ! $request instanceof DispatchRequest || $ticket->claims != $request
            || $ticket->issuedAt > new DateTimeImmutable || $ticket->expiresAt <= new DateTimeImmutable) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Stale or foreign dispatch ticket');
        }
        $lease = $this->authority->claims('writer', [$request]);
        $fields = get_object_vars($ticket);
        unset($fields['signatureDigest']);
        if ($lease['egressFenceRef'] !== $ticket->egressFenceRef || $lease['issuerRef'] !== $ticket->issuerRef
            || ! hash_equals($this->signature($fields), $ticket->signatureDigest)) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Revoked or invalid dispatch ticket');
        }
    }

    private function signature(array $fields): string
    {
        return 'hmac-sha256:'.hash_hmac('sha256', EdufyMerchantCredentials::json($fields), $this->authority->key('dispatch'));
    }
}
