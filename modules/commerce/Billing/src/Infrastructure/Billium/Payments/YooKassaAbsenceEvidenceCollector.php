<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Payments;

use Billium\Contracts\Exceptions\ProblemException;
use Billium\Execution\Contracts\ExecutionStore;
use Billium\Execution\Data\AbsenceCertificate;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\LookupRequest;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\ProviderLookupResult;
use Billium\Execution\Enums\ProviderLookupState;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use LogicException;

final readonly class YooKassaAbsenceEvidenceCollector
{
    public function __construct(private EdufyMerchantCredentials $authority, private YooKassaAbsenceVerifier $verifier) {}

    public function recover(YooKassaPaymentDriver $driver, LookupRequest $request, MerchantRevision $merchant, CapabilitySnapshot $cap): ProviderLookupResult
    {
        EdufyDispatchEgress::assertTx0();
        $binding = $request->binding;
        $store = app(ExecutionStore::class);
        $attempt = $store->attemptForOperation($binding->scope, $request->operationRef);
        $operation = $store->operation($binding->scope, $request->operationRef);
        if (! $attempt || ! $operation || $operation->binding != $binding || $attempt->providerReference !== $request->providerReference
            || ! $attempt->startedAt || ! $attempt->requestDeadlineAt || ! $cap->absenceCertification || ! $cap->inventoryComplete || $binding->scope != $merchant->scope
            || $binding->merchantRevisionRef !== $merchant->revisionRef || $binding->merchantAccountRef !== $merchant->merchantAccountRef
            || $binding->capabilityDigest !== $cap->digest || $merchant->capabilityDigest !== $cap->digest) {
            return YooKassaPaymentDriver::unknown('inventory_not_qualified');
        }
        try {
            $closed = $this->authority->claims('closed-dispatch', [$binding, $request->operationRef, $request->providerReference,
                $cap->details->lookupNamespace, $cap->qualificationEvidenceRef]);
            if (($closed['retired'] ?? null) !== true || ($closed['egressClosed'] ?? null) !== true
                || ($closed['effectKind'] ?? null) !== $operation->kind->value
                || ! in_array($closed['effectKind'] ?? null, ['charge', 'authorize', 'refund'], true)) {
                return YooKassaPaymentDriver::unknown('dispatch_not_closed');
            }
            $from = new DateTimeImmutable($closed['coverageFrom']);
            $through = new DateTimeImmutable($closed['coverageThrough']);
            $window = $this->authority->claims('inventory', [$merchant, $from]);
            if ($from > $attempt->startedAt || $through < $attempt->requestDeadlineAt || $through > new DateTimeImmutable || $through < $from || new DateTimeImmutable($window['coverageThrough']) != $through
                || trim($window['watermark']) === '' || $window['providerNamespace'] !== $cap->details->lookupNamespace) {
                return YooKassaPaymentDriver::unknown('inventory_window_mismatch');
            }
            $credentials = $this->authority->resolve($merchant, 'inventory');
            $seen = $items = [];
            $cursor = null;
            do {
                $page = $driver->inventory($merchant, $credentials, $from, $cursor);
                if ($page->accountRef !== $merchant->merchantAccountRef || $page->qualificationEvidenceRef !== $cap->qualificationEvidenceRef) {
                    return YooKassaPaymentDriver::unknown('foreign_inventory');
                }
                foreach ($page->evidence as $evidence) {
                    $snapshot = $driver->normalize($evidence, $cap);
                    if ($snapshot->providerReference === $request->providerReference || $snapshot->operationRef === $request->operationRef) {
                        if ($snapshot->providerReference !== $request->providerReference || $snapshot->operationRef !== $request->operationRef) {
                            return YooKassaPaymentDriver::unknown('inventory_identity_conflict');
                        }

                        return new ProviderLookupResult($snapshot->normalizedStatus === 'pending' ? ProviderLookupState::Pending : ProviderLookupState::Found,
                            $evidence, $snapshot, null, null, null);
                    }
                    $items[] = $evidence->payloadDigest;
                }
                $cursor = $page->nextCursor;
                if ($cursor !== null && isset($seen[$cursor])) {
                    return YooKassaPaymentDriver::unknown('inventory_cursor_cycle');
                }
                $seen[$cursor ?? ''] = true;
            } while ($cursor !== null);
            sort($items, SORT_STRING);
            if (! $page->complete || $page->completenessWatermark !== $window['watermark']
                || ! hash_equals($window['inventoryDigest'], 'sha256:'.hash('sha256', EdufyMerchantCredentials::json($items)))) {
                return YooKassaPaymentDriver::unknown('inventory_not_complete');
            }
            $fields = ['certificateRef' => $closed['certificateRef'], 'binding' => $binding, 'providerReference' => $request->providerReference,
                'providerNamespace' => $cap->details->lookupNamespace, 'providerCompletenessWatermark' => $page->completenessWatermark,
                'coverageFrom' => $from, 'coverageThrough' => $through, 'closedDispatchManifestDigest' => $closed['closedDispatchManifestDigest'],
                'retirementProofDigest' => $closed['retirementProofDigest'], 'egressFenceRef' => $closed['egressFenceRef'],
                'qualificationEvidenceRef' => $cap->qualificationEvidenceRef, 'issuerRef' => config('edufy-billing-host.execution.absence_issuer'),
                'expiresAt' => new DateTimeImmutable('@'.min($closed['expiresAt'], $window['expiresAt']))];
            $unsigned = new AbsenceCertificate(...($fields + ['signatureDigest' => 'unsigned']));
            $mac = hash_hmac('sha256', YooKassaAbsenceVerifier::canonicalSigningPayload($unsigned, $binding), $this->authority->key('absence'));
            $certificate = new AbsenceCertificate(...($fields + ['signatureDigest' => 'hmac-sha256:'.$mac]));
            $this->verifier->verify($certificate, $binding);

            return new ProviderLookupResult(ProviderLookupState::CertifiedAbsent, null, null, $certificate, null, null);
        } catch (ProblemException|ConnectionException|RequestException|LogicException) {
            return YooKassaPaymentDriver::unknown('absence_unproven');
        }
    }
}
