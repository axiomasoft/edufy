<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Payments;

use Billium\Contracts\Enums\ProblemCode;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Execution\Contracts\MerchantCredentials;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\ProviderEvidence;
use Billium\Execution\Data\ResolvedCredentials;
use DateTimeImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use LogicException;

final class EdufyMerchantCredentials implements MerchantCredentials
{
    public function __construct(#[\SensitiveParameter] private readonly string $evidenceKey = '') {}

    public function evidence(ExecutionScope $scope, string $provider, string $account, string $event, array $payload, ?string $archiveRef = null): ProviderEvidence
    {
        $material = self::json($payload);
        $digest = hash('sha256', $material);
        $ref = 'evidence:'.hash('sha256', self::json([$scope, $provider, $account, $event, $digest]));
        $secureRef = $archiveRef ?? 'billium/evidence/'.substr($ref, strlen('evidence:'));
        $mac = $this->evidenceSignature($scope, $provider, $account, $event, $digest, $secureRef);
        if ($archiveRef === null) {
            EdufyDispatchEgress::assertTx0();
            if (! Storage::disk('local')->put($secureRef, Crypt::encryptString($material))) {
                throw new LogicException('Provider evidence archive unavailable');
            }
        }
        $time = new DateTimeImmutable;

        return new ProviderEvidence($ref, $scope, $provider, $account, $event, $digest, 'authenticated',
            $provider.'.v1', $time, ['material' => $payload, 'mac' => $mac], $secureRef);
    }

    /** Pure reauthentication of the original envelope, including on reducer replay. */
    public function verified(ProviderEvidence $evidence, string $provider, string $account): array
    {
        $payload = $evidence->sanitizedPayload['material'] ?? null;
        if ($evidence->providerId !== $provider || $evidence->merchantAccountRef !== $account
            || $evidence->handlerContractVersion !== $provider.'.v1' || ! is_array($payload)
            || $evidence->providerEventId === null || ! hash_equals($evidence->payloadDigest, hash('sha256', self::json($payload)))
            || ! hash_equals($this->evidenceSignature($evidence->scope, $provider, $account, $evidence->providerEventId,
                $evidence->payloadDigest, $evidence->securePayloadRef), $evidence->sanitizedPayload['mac'] ?? '')) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Unauthenticated provider evidence');
        }

        return $payload;
    }

    private function evidenceSignature(ExecutionScope $scope, string $provider, string $account, string $event, string $digest, ?string $archiveRef): string
    {
        if (strlen($this->evidenceKey) < 32) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Provider evidence key unavailable');
        }

        return hash_hmac('sha256', self::json(['edufy.provider_evidence.v1', $scope, $provider, $account, $event, $digest, $archiveRef]), $this->evidenceKey);
    }

    public function resolve(MerchantRevision $revision, string $purpose): ResolvedCredentials
    {
        $claims = $this->claims('credential', [$revision->scope, $revision->revisionRef, $revision->merchantAccountRef,
            $revision->credentialVersionRef, $revision->credentialRef->locator, $purpose]);

        return new ResolvedCredentials($revision->merchantAccountRef, $revision->credentialVersionRef,
            $revision->credentialRef, $purpose, new DateTimeImmutable('@'.$claims['expiresAt']), $claims['continuityProofRef']);
    }

    /** Secret bytes never enter a Billium DTO or a provider evidence record. */
    public function material(ResolvedCredentials $credentials, string $account, string $purpose): array
    {
        EdufyDispatchEgress::assertTx0();
        if ($credentials->expiresAt <= new DateTimeImmutable || $credentials->merchantAccountRef !== $account
            || $credentials->purpose !== $purpose) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Expired or foreign merchant credential');
        }
        $grant = $this->claims('material', [$credentials->secretRef->locator, $account, $credentials->credentialVersionRef,
            $purpose, $credentials->continuityProofRef]);
        // FileSecrets loads only explicitly declared credentials from the service's wire.json at bootstrap.
        $name = $grant['credentialName'] ?? '';
        if (! is_string($name) || ! preg_match('/\A[A-Z][A-Z0-9_]*_CREDENTIAL\z/', $name)
            || ! in_array($name, explode(',', (string) getenv('EDUFY_WIRE_CREDENTIAL_NAMES')), true)) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Undeclared merchant credential');
        }
        $secret = getenv($name);
        if ($secret === false || ! hash_equals($grant['credentialDigest'] ?? '', hash('sha256', $secret))) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Merchant credential version unavailable');
        }
        $material = json_decode($secret, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($material)) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Invalid merchant credential');
        }

        return $material;
    }

    /** The authority atomically publishes signed, bounded dossiers on the read-only FileSecrets mount. */
    public function claims(string $kind, array $identity): array
    {
        EdufyDispatchEgress::assertTx0();
        if (! preg_match('/\A[a-z][a-z-]*\z/', $kind)) {
            throw new LogicException('Invalid dossier type');
        }
        $digest = hash('sha256', self::json($identity));
        $directory = config('edufy-billing-host.execution.directory');
        $file = $directory.'/'.$kind.'-'.$digest.'.json';
        $bytes = is_file($file) ? file_get_contents($file) : false;
        $envelope = $bytes === false ? null : json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $claims = $envelope['claims'] ?? null;
        if (! is_array($claims) || ($claims['kind'] ?? null) !== $kind || ($claims['identity'] ?? null) !== $digest
            || ! is_int($claims['expiresAt'] ?? null) || $claims['expiresAt'] <= time()
            || ! is_string($envelope['signature'] ?? null)
            || ! hash_equals(hash_hmac('sha256', self::json($claims), $this->key('authority')), $envelope['signature'])) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Missing, expired or unauthenticated '.$kind.' evidence');
        }

        return $claims;
    }

    public function key(string $name): string
    {
        if (! in_array($name, ['authority', 'absence', 'dispatch'], true)) {
            throw new LogicException('Unknown execution key');
        }
        $file = config('edufy-billing-host.execution.directory').'/billing.'.$name.'.key';
        $key = is_file($file) ? rtrim((string) file_get_contents($file), "\r\n") : '';
        if (strlen($key) < 32) {
            throw new ProblemException(ProblemCode::AuthDenied, 'Execution signing key unavailable');
        }

        return $key;
    }

    public static function json(mixed $value): string
    {
        return json_encode(self::ordered($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function ordered(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof DateTimeImmutable) {
            return $value->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        }
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::ordered(...), $value);
    }
}
