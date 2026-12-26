<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Payments;

use Billium\Contracts\Enums\ProblemCode;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Execution\Contracts\ProviderAbsenceVerifier;
use Billium\Execution\Data\AbsenceCertificate;
use Billium\Execution\Data\FrozenBinding;
use DateTimeImmutable;
use DateTimeZone;

final readonly class YooKassaAbsenceVerifier implements ProviderAbsenceVerifier
{
    public const string UTC_MICROSECONDS_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(private EdufyMerchantCredentials $authority) {}

    public function verify(AbsenceCertificate $certificate, FrozenBinding $binding): void
    {
        EdufyDispatchEgress::assertTx0();
        $now = new DateTimeImmutable;
        if ($binding->driverId !== 'yookassa' || $binding->driverContractVersion !== 'yookassa.v1'
            || self::canonicalBindingArray($binding) !== self::canonicalBindingArray($certificate->binding)
            || $certificate->issuerRef !== config('edufy-billing-host.execution.absence_issuer')
            || $certificate->expiresAt <= $now || $certificate->coverageThrough > $now
            || $certificate->coverageFrom > $certificate->coverageThrough || trim($certificate->providerCompletenessWatermark) === ''
            || ! preg_match('/\Asha256:[a-f0-9]{64}\z/', $certificate->closedDispatchManifestDigest)
            || ! preg_match('/\Asha256:[a-f0-9]{64}\z/', $certificate->retirementProofDigest)
            || ! hash_equals('hmac-sha256:'.hash_hmac('sha256', self::canonicalSigningPayload($certificate, $binding),
                $this->authority->key('absence')), $certificate->signatureDigest)) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Invalid YooKassa absence certificate');
        }
    }

    public static function canonicalSigningPayload(AbsenceCertificate $certificate, FrozenBinding $binding): string
    {
        $utc = new DateTimeZone('UTC');
        $payload = [
            'binding' => self::canonicalBindingArray($binding),
            'certificate_ref' => $certificate->certificateRef,
            'closed_dispatch_manifest_digest' => $certificate->closedDispatchManifestDigest,
            'coverage_from' => $certificate->coverageFrom->setTimezone($utc)->format(self::UTC_MICROSECONDS_FORMAT),
            'coverage_through' => $certificate->coverageThrough->setTimezone($utc)->format(self::UTC_MICROSECONDS_FORMAT),
            'egress_fence_ref' => $certificate->egressFenceRef,
            'expires_at' => $certificate->expiresAt->setTimezone($utc)->format(self::UTC_MICROSECONDS_FORMAT),
            'issuer_ref' => $certificate->issuerRef,
            'provider_completeness_watermark' => $certificate->providerCompletenessWatermark,
            'provider_namespace' => $certificate->providerNamespace,
            'provider_reference' => $certificate->providerReference,
            'qualification_evidence_ref' => $certificate->qualificationEvidenceRef,
            'retirement_proof_digest' => $certificate->retirementProofDigest,
            'schema_version' => 'edufy.absence_cert.v1',
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    private static function canonicalBindingArray(FrozenBinding $binding): array
    {
        $origin = null;
        if ($binding->origin !== null) {
            $origin = [
                'authorization_ref' => $binding->origin->authorizationRef,
                'basis_digest' => $binding->origin->basisDigest,
                'business_intent_ref' => $binding->origin->businessIntentRef,
                'execution_profile' => $binding->origin->executionProfile,
                'operation_ref' => $binding->origin->operationRef,
                'period_ref' => $binding->origin->periodRef,
                'policy_version' => $binding->origin->policyVersion,
                'routing_epoch' => $binding->origin->routingEpoch,
                'scope' => [
                    'environment' => $binding->origin->scope->environment,
                    'installation_ref' => $binding->origin->scope->installationRef,
                    'intent_owner_namespace' => $binding->origin->scope->intentOwnerNamespace,
                    'seller_ref' => $binding->origin->scope->sellerRef,
                ],
                'source_context' => $binding->origin->sourceContext,
            ];
        }

        return [
            'business_intent_ref' => $binding->businessIntentRef,
            'canonicalization_version' => $binding->canonicalizationVersion,
            'capability_digest' => $binding->capabilityDigest,
            'collection_authorization_ref' => $binding->collectionAuthorizationRef,
            'driver_contract_version' => $binding->driverContractVersion,
            'driver_id' => $binding->driverId,
            'execution_profile' => $binding->executionProfile,
            'merchant_account_ref' => $binding->merchantAccountRef,
            'merchant_revision_ref' => $binding->merchantRevisionRef,
            'origin' => $origin,
            'root_operation_ref' => $binding->rootOperationRef,
            'scope' => [
                'environment' => $binding->scope->environment,
                'installation_ref' => $binding->scope->installationRef,
                'intent_owner_namespace' => $binding->scope->intentOwnerNamespace,
                'seller_ref' => $binding->scope->sellerRef,
            ],
            'semantic_digest' => $binding->semanticDigest,
            'source_context' => $binding->sourceContext,
            'source_order_ref' => $binding->sourceOrderRef,
        ];
    }
}
