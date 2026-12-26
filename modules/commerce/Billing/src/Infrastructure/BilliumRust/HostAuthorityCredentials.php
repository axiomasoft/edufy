<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use LogicException;
use SensitiveParameter;

/** Host-owned HMAC-verified execution dossiers and encrypted provider evidence archives. */
final readonly class HostAuthorityCredentials
{
    public function __construct(#[SensitiveParameter] private string $evidenceKey = '') {}

    /** @return array<string, mixed> */
    public function claims(string $kind, array $identity): array
    {
        TransactionGuard::assertTx0();
        if (! preg_match('/\A[a-z][a-z-]*\z/', $kind)) {
            throw new LogicException('Invalid dossier type');
        }
        $digest = hash('sha256', CanonicalDigest::json($identity));
        $directory = (string) config('edufy-billing-host.execution.directory');
        $file = $directory.'/'.$kind.'-'.$digest.'.json';
        $bytes = is_file($file) ? file_get_contents($file) : false;
        $envelope = $bytes === false ? null : json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $claims = $envelope['claims'] ?? null;
        if (! is_array($claims) || ($claims['kind'] ?? null) !== $kind || ($claims['identity'] ?? null) !== $digest
            || ! is_int($claims['expiresAt'] ?? null) || $claims['expiresAt'] <= time()
            || ! is_string($envelope['signature'] ?? null)
            || ! hash_equals(hash_hmac('sha256', CanonicalDigest::json($claims), $this->key('authority')), $envelope['signature'])) {
            throw new DomainException('Missing, expired or unauthenticated '.$kind.' evidence');
        }

        return $claims;
    }

    /** @return array<string, mixed> */
    public function material(string $locator, string $account, string $versionRef, string $purpose, string $continuityProofRef, DateTimeImmutable $expiresAt): array
    {
        TransactionGuard::assertTx0();
        if ($expiresAt <= new DateTimeImmutable) {
            throw new DomainException('Expired or foreign merchant credential');
        }
        $grant = $this->claims('material', [$locator, $account, $versionRef, $purpose, $continuityProofRef]);
        $name = $grant['credentialName'] ?? '';
        if (! is_string($name) || ! preg_match('/\A[A-Z][A-Z0-9_]*_CREDENTIAL\z/', $name)
            || ! in_array($name, explode(',', (string) getenv('EDUFY_WIRE_CREDENTIAL_NAMES')), true)) {
            throw new DomainException('Undeclared merchant credential');
        }
        $secret = getenv($name);
        if ($secret === false || ! hash_equals($grant['credentialDigest'] ?? '', hash('sha256', $secret))) {
            throw new DomainException('Merchant credential version unavailable');
        }
        $material = json_decode($secret, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($material)) {
            throw new DomainException('Invalid merchant credential');
        }

        return $material;
    }

    /** @return array<string, mixed> */
    public function storeEvidence(array $scope, string $provider, string $account, string $event, array $payload, ?string $archiveRef = null): array
    {
        $material = CanonicalDigest::json($payload);
        $digest = hash('sha256', $material);
        $ref = 'evidence:'.hash('sha256', CanonicalDigest::json([$scope, $provider, $account, $event, $digest]));
        $secureRef = $archiveRef ?? 'billium/evidence/'.substr($ref, strlen('evidence:'));
        $mac = $this->evidenceSignature($scope, $provider, $account, $event, $digest, $secureRef);
        if ($archiveRef === null) {
            TransactionGuard::assertTx0();
            if (! Storage::disk('local')->put($secureRef, Crypt::encryptString($material))) {
                throw new LogicException('Provider evidence archive unavailable');
            }
        }

        return [
            'evidenceRef' => $ref,
            'scope' => $scope,
            'providerId' => $provider,
            'merchantAccountRef' => $account,
            'providerEventId' => $event,
            'payloadDigest' => $digest,
            'trustLevel' => 'authenticated',
            'handlerContractVersion' => $provider.'.v1',
            'receivedAt' => (new DateTimeImmutable)->format('Y-m-d\TH:i:s.u\Z'),
            'sanitizedPayload' => ['material' => $payload, 'mac' => $mac],
            'securePayloadRef' => $secureRef,
        ];
    }

    /** @param array<string, mixed> $evidence @return array<string, mixed> */
    public function verifyEvidence(array $evidence, string $provider, string $account): array
    {
        $payload = $evidence['sanitizedPayload']['material'] ?? null;
        if (($evidence['providerId'] ?? null) !== $provider || ($evidence['merchantAccountRef'] ?? null) !== $account
            || ($evidence['handlerContractVersion'] ?? null) !== $provider.'.v1' || ! is_array($payload)
            || ($evidence['providerEventId'] ?? null) === null
            || ! hash_equals((string) ($evidence['payloadDigest'] ?? ''), hash('sha256', CanonicalDigest::json($payload)))
            || ! hash_equals($this->evidenceSignature((array) ($evidence['scope'] ?? []), $provider, $account,
                (string) $evidence['providerEventId'], (string) $evidence['payloadDigest'],
                isset($evidence['securePayloadRef']) ? (string) $evidence['securePayloadRef'] : null),
                (string) ($evidence['sanitizedPayload']['mac'] ?? ''))) {
            throw new DomainException('Unauthenticated provider evidence');
        }

        return $payload;
    }

    public function key(string $name): string
    {
        if (! in_array($name, ['authority', 'absence', 'dispatch', 'evidence', 'atol-callback'], true)) {
            throw new LogicException('Unknown execution key');
        }
        $file = config('edufy-billing-host.execution.directory').'/billing.'.$name.'.key';
        $key = is_file($file) ? rtrim((string) file_get_contents($file), "\r\n") : '';
        if (strlen($key) < 32) {
            throw new DomainException('Execution signing key unavailable');
        }

        return $key;
    }

    private function evidenceSignature(array $scope, string $provider, string $account, string $event, string $digest, ?string $archiveRef): string
    {
        $key = $this->evidenceKey !== '' ? $this->evidenceKey : $this->key('evidence');
        if (strlen($key) < 32) {
            throw new DomainException('Provider evidence key unavailable');
        }

        return hash_hmac('sha256', CanonicalDigest::json(['edufy.provider_evidence.v1', $scope, $provider, $account, $event, $digest, $archiveRef]), $key);
    }
}
