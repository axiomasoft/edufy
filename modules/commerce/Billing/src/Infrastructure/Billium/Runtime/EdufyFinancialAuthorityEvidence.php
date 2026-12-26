<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Runtime;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Billium\Core\Contracts\Runtime\FinancialAuthorityEvidence;
use Billium\Core\Data\Runtime\AccountCoverage;
use Billium\Core\Data\Runtime\ActivationCertificate;
use Billium\Core\Data\Runtime\FinancialAdmissionToken;
use Billium\Core\Data\Runtime\FinancialScope;
use Billium\Core\Data\Runtime\NamespaceDisposition;
use Billium\Core\Data\Runtime\OwnerSessionIdentity;
use Billium\Core\Data\Runtime\RecoveryCoverage;
use Billium\Core\Data\Runtime\RetirementProof;
use Billium\Core\Data\Runtime\UnresolvedDisposition;
use Billium\Core\Data\Runtime\VerifiedProcessAdmission;
use Billium\Core\Data\Runtime\VerifiedSessionAuthorization;
use Closure;
use DateTimeImmutable;
use Edufy\Wire\Client\CallContext;
use LogicException;

final class EdufyFinancialAuthorityEvidence implements FinancialAuthorityEvidence
{
    private ?VerifiedProcessAdmission $admission = null;

    private array $transitions = [];

    public function __construct(private readonly FinancialSessionAuthorityClient $authority, private readonly Closure $ownerClient) {}

    public function prepare(string $installation, string $seller, string $environment, string $actor): array
    {
        $this->admission = null;
        $this->transitions = [];
        OwnerAdmission::require('commerce.billium.financial_session');
        $lease = $this->authority->read($installation, $seller, $environment, $actor);
        if ($lease === null) {
            return [];
        }
        [$claims, $admission] = $lease;
        $school = str_starts_with($seller, 'seller:school:') ? substr($seller, 14) : null;
        $owner = $school === null ? 'identity' : 'school';
        $operation = $school === null ? 'identity.global_grants.evaluate' : 'school.actor_context.resolve';
        $scope = ['owner' => $owner, 'type' => $school === null ? 'platform' : 'school', 'id' => $school,
            'purpose' => $school === null ? 'global_grants.evaluate' : 'actor_context.resolve'];
        $permission = 'billing.manage';
        $payload = $school === null ? ['actor_id' => $actor, 'permission' => 'platform.administer', 'panel_id' => null, 'context' => null]
            : ['actor_id' => $actor, 'school_id' => $school, 'permissions' => [$permission], 'purpose' => 'billium.financial_session'];
        $reply = ($this->ownerClient)($owner)->call($operation, $payload, new CallContext(CallContext::uuid(), CallContext::uuid(), $scope));
        $result = $reply->data['result'] ?? [];
        $authorized = ($result['allowed'] ?? null) === true;
        if ($school !== null) {
            $authorized = ($result['actor_id'] ?? null) === $actor
                && in_array($school, array_column($result['memberships'] ?? [], 'school_id'), true)
                && array_any($result['roles'] ?? [], static fn ($role) => $role['permission'] === $permission && ! empty($role['role']));
        }
        if (! $reply->ok() || $reply->pending() || ! $authorized) {
            throw new LogicException('Financial authority denied by '.$owner);
        }

        $transitions = [];
        foreach ($claims['transitions'] as $row) {
            $proof = $this->authorization($row);
            if ($proof->owner != new OwnerSessionIdentity($installation, $admission->token->ownerSessionRef,
                $admission->token->deploymentGeneration, $admission->token->attachmentGeneration, $admission->token->authorityEpoch)
                || $proof->audience !== 'billium.financial_session_control.v1'
                || in_array($proof->nonce, $claims['revokedNonces'], true)) {
                throw new LogicException('Foreign or revoked financial transition');
            }
            $transitions[$proof->transitionRef] = $proof;
        }
        $this->transitions = $transitions;
        $this->admission = $admission;

        return $claims;
    }

    private function authorization(array $row): VerifiedSessionAuthorization
    {
        $row['owner'] = new OwnerSessionIdentity(...$row['owner']);
        $row['expiresAt'] = new DateTimeImmutable($row['expiresAt']);
        if (isset($row['activationCertificate'])) {
            $certificate = $row['activationCertificate'];
            $coverage = $certificate['coverage'];
            $coverage['recoveryHorizon'] = new DateTimeImmutable($coverage['recoveryHorizon']);
            $coverage['perAccountWatermarks'] = array_map(static function (array $item): AccountCoverage {
                $item['from'] = new DateTimeImmutable($item['from']);
                $item['through'] = new DateTimeImmutable($item['through']);

                return new AccountCoverage(...$item);
            }, $coverage['perAccountWatermarks']);
            $coverage['unresolved'] = array_map(static fn ($item) => new UnresolvedDisposition(...$item), $coverage['unresolved']);
            $coverage['namespaceStates'] = array_map(static function (array $item): NamespaceDisposition {
                $item['scope'] = new FinancialScope(...$item['scope']);

                return new NamespaceDisposition(...$item);
            }, $coverage['namespaceStates']);
            $certificate['coverage'] = new RecoveryCoverage(...$coverage);
            $certificate['expiresAt'] = new DateTimeImmutable($certificate['expiresAt']);
            $certificate['newOwner'] = new OwnerSessionIdentity(...$certificate['newOwner']);
            $row['activationCertificate'] = new ActivationCertificate(...$certificate);
        }
        if (isset($row['retirementProof'])) {
            $proof = $row['retirementProof'];
            $proof['issuedAt'] = new DateTimeImmutable($proof['issuedAt']);
            $proof['oldOwner'] = new OwnerSessionIdentity(...$proof['oldOwner']);
            $row['retirementProof'] = new RetirementProof(...$proof);
        }

        return new VerifiedSessionAuthorization(...$row);
    }

    public function token(string $installation): ?FinancialAdmissionToken
    {
        $token = $this->admission?->token;

        return $token?->installationRef === $installation && ! $token->expired(new DateTimeImmutable) ? $token : null;
    }

    public function process(string $installationRef, string $processRef, string $nonce): ?VerifiedProcessAdmission
    {
        $verified = $this->admission;
        $token = $verified?->token;

        return $token?->installationRef === $installationRef && $token->processRef === $processRef
            && $token->nonce === $nonce && ! $token->expired(new DateTimeImmutable) ? $verified : null;
    }

    public function transition(string $installationRef, string $transitionRef): ?VerifiedSessionAuthorization
    {
        $proof = $this->transitions[$transitionRef] ?? null;

        return $this->token($installationRef) !== null && $proof?->owner->installationRef === $installationRef
            && $proof->expiresAt > new DateTimeImmutable ? $proof : null;
    }
}
