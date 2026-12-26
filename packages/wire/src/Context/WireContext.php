<?php

declare(strict_types=1);

namespace Edufy\Wire\Context;

use InvalidArgumentException;

final readonly class WireContext
{
    public const int MAX_HOP_COUNT = 2;

    public const int MAX_SKEW_MS = 30_000;

    public function __construct(
        public string $issuerService,
        public string $audienceService,
        public string $operationId,
        public string $correlationId,
        public string $scopeType,
        public ?string $scopeId,
        public ?string $actorId,
        public ?string $roleSlug,
        public int $policyEpoch,
        public int $issuedAtUnixMs,
        public string $nonce,
        public int $hopCount = 0,
    ) {
        if ($hopCount < 0 || $hopCount > self::MAX_HOP_COUNT) {
            throw new InvalidArgumentException(sprintf('Wire hop_count %d exceeds max %d.', $hopCount, self::MAX_HOP_COUNT));
        }
        if (strlen($nonce) < 16) {
            throw new InvalidArgumentException('Wire nonce must be at least 16 bytes.');
        }
        if ($policyEpoch < 0) {
            throw new InvalidArgumentException('Wire policyEpoch must be >= 0.');
        }
    }

    #[\NoDiscard]
    public function nextHop(string $nextIssuer, string $nextAudience, string $newNonce, int $nowUnixMs): self
    {
        return new self(
            issuerService: $nextIssuer,
            audienceService: $nextAudience,
            operationId: $this->operationId,
            correlationId: $this->correlationId,
            scopeType: $this->scopeType,
            scopeId: $this->scopeId,
            actorId: $this->actorId,
            roleSlug: $this->roleSlug,
            policyEpoch: $this->policyEpoch,
            issuedAtUnixMs: $nowUnixMs,
            nonce: $newNonce,
            hopCount: $this->hopCount + 1,
        );
    }

    /** @return array<string, int|string|null> */
    public function toArray(): array
    {
        return [
            'version' => 1,
            'issuer_service' => $this->issuerService,
            'audience_service' => $this->audienceService,
            'operation_id' => $this->operationId,
            'correlation_id' => $this->correlationId,
            'scope_type' => $this->scopeType,
            'scope_id' => $this->scopeId,
            'actor_id' => $this->actorId,
            'role_slug' => $this->roleSlug,
            'policy_epoch' => $this->policyEpoch,
            'issued_at_unix_ms' => $this->issuedAtUnixMs,
            'nonce' => $this->nonce,
            'hop_count' => $this->hopCount,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (($data['version'] ?? null) !== 1) {
            throw new InvalidArgumentException('Unsupported WireContext version.');
        }

        return new self(
            issuerService: self::requireString($data, 'issuer_service'),
            audienceService: self::requireString($data, 'audience_service'),
            operationId: self::requireString($data, 'operation_id'),
            correlationId: self::requireString($data, 'correlation_id'),
            scopeType: self::requireString($data, 'scope_type'),
            scopeId: self::optionalString($data, 'scope_id'),
            actorId: self::optionalString($data, 'actor_id'),
            roleSlug: self::optionalString($data, 'role_slug'),
            policyEpoch: self::requireInt($data, 'policy_epoch'),
            issuedAtUnixMs: self::requireInt($data, 'issued_at_unix_ms'),
            nonce: self::requireString($data, 'nonce'),
            hopCount: self::requireInt($data, 'hop_count', 0),
        );
    }

    /** @param array<string, mixed> $data */
    private static function requireString(array $data, string $key): string
    {
        $val = $data[$key] ?? null;
        if (! is_string($val) || $val === '') {
            throw new InvalidArgumentException(sprintf('WireContext field "%s" must be a non-empty string.', $key));
        }

        return $val;
    }

    /** @param array<string, mixed> $data */
    private static function optionalString(array $data, string $key): ?string
    {
        $val = $data[$key] ?? null;
        if ($val === null) {
            return null;
        }
        if (! is_string($val)) {
            throw new InvalidArgumentException(sprintf('WireContext field "%s" must be string|null.', $key));
        }

        return $val;
    }

    /** @param array<string, mixed> $data */
    private static function requireInt(array $data, string $key, ?int $default = null): int
    {
        $val = $data[$key] ?? $default;
        if (! is_int($val)) {
            throw new InvalidArgumentException(sprintf('WireContext field "%s" must be an integer.', $key));
        }

        return $val;
    }
}
