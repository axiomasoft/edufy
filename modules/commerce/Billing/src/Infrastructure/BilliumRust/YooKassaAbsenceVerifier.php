<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/** Neutral HMAC-SHA256 absence certificate verifier for YooKassa reconciliation. */
final readonly class YooKassaAbsenceVerifier
{
    public const string UTC_MICROSECONDS_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(private HostAuthorityCredentials $authority) {}

    /**
     * @param  array<string, mixed>  $certificate
     * @param  array<string, mixed>  $binding
     */
    public function verify(array $certificate, array $binding): void
    {
        TransactionGuard::assertTx0();
        $now = new DateTimeImmutable;
        $expiresAt = new DateTimeImmutable((string) ($certificate['expires_at'] ?? '1970-01-01T00:00:00Z'));
        $coverageFrom = new DateTimeImmutable((string) ($certificate['coverage_from'] ?? '9999-01-01T00:00:00Z'));
        $coverageThrough = new DateTimeImmutable((string) ($certificate['coverage_through'] ?? '9999-01-01T00:00:00Z'));
        if (($binding['driver_id'] ?? null) !== 'yookassa'
            || ($binding['driver_contract_version'] ?? null) !== 'yookassa.v1'
            || ($certificate['binding'] ?? null) !== $binding
            || ($certificate['issuer_ref'] ?? null) !== config('edufy-billing-host.execution.absence_issuer')
            || $expiresAt <= $now
            || $coverageThrough > $now
            || $coverageFrom > $coverageThrough
            || trim((string) ($certificate['provider_completeness_watermark'] ?? '')) === ''
            || preg_match('/\Asha256:[a-f0-9]{64}\z/', (string) ($certificate['closed_dispatch_manifest_digest'] ?? '')) !== 1
            || preg_match('/\Asha256:[a-f0-9]{64}\z/', (string) ($certificate['retirement_proof_digest'] ?? '')) !== 1
            || ! hash_equals(
                'hmac-sha256:'.hash_hmac('sha256', self::canonicalSigningPayload($certificate, $binding), $this->authority->key('absence')),
                (string) ($certificate['signature_digest'] ?? ''),
            )) {
            throw new DomainException('Invalid YooKassa absence certificate');
        }
    }

    /**
     * @param  array<string, mixed>  $certificate
     * @param  array<string, mixed>  $binding
     */
    public static function canonicalSigningPayload(array $certificate, array $binding): string
    {
        $utc = new DateTimeZone('UTC');
        $fmt = static fn (mixed $v): string => ($v instanceof DateTimeImmutable ? $v : new DateTimeImmutable((string) $v))
            ->setTimezone($utc)->format(self::UTC_MICROSECONDS_FORMAT);

        $payload = [
            'binding' => $binding,
            'certificate_ref' => (string) ($certificate['certificate_ref'] ?? ''),
            'closed_dispatch_manifest_digest' => (string) ($certificate['closed_dispatch_manifest_digest'] ?? ''),
            'coverage_from' => $fmt($certificate['coverage_from']),
            'coverage_through' => $fmt($certificate['coverage_through']),
            'egress_fence_ref' => (string) ($certificate['egress_fence_ref'] ?? ''),
            'expires_at' => $fmt($certificate['expires_at']),
            'issuer_ref' => (string) ($certificate['issuer_ref'] ?? ''),
            'provider_completeness_watermark' => (string) ($certificate['provider_completeness_watermark'] ?? ''),
            'provider_namespace' => (string) ($certificate['provider_namespace'] ?? ''),
            'provider_reference' => (string) ($certificate['provider_reference'] ?? ''),
            'qualification_evidence_ref' => (string) ($certificate['qualification_evidence_ref'] ?? ''),
            'retirement_proof_digest' => (string) ($certificate['retirement_proof_digest'] ?? ''),
            'schema_version' => 'edufy.absence_cert.v1',
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
