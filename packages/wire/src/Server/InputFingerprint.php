<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

final readonly class InputFingerprint
{
    public const string JCS_V1_PREFIX = 'jcs-sha256-v1:';

    public function __construct(public string $jcsV1, public string $legacyV0) {}

    public static function forWireEnvelope(string $operationId, object $rawEnvelope, array $assocEnvelope): self
    {
        $input = (object) [
            'operation' => $operationId,
            'scope' => $rawEnvelope->scope ?? null,
            'payload' => $rawEnvelope->payload ?? null,
            'expected_revision' => $rawEnvelope->expected_revision ?? null,
        ];

        return new self(self::JCS_V1_PREFIX.hash('sha256', JsonCanonicalizer::canonicalize($input)),
            self::legacyHash($operationId, $assocEnvelope));
    }

    /** Preserve the pre-JCS writer exactly, including PHP array key coercion and sorting. */
    public static function legacyHash(string $operationId, array $envelope): string
    {
        $canonical = static function (mixed $v) use (&$canonical): mixed {
            if (is_array($v)) {
                if (! array_is_list($v)) {
                    ksort($v);
                }

                return array_map($canonical, $v);
            }

            return $v;
        };

        return hash('sha256', (string) json_encode($canonical([
            'operation' => $operationId, 'scope' => $envelope['scope'] ?? null, 'payload' => $envelope['payload'] ?? null,
            'expected_revision' => $envelope['expected_revision'] ?? null,
        ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function matchesStored(string $storedHash): bool
    {
        return hash_equals(str_starts_with($storedHash, self::JCS_V1_PREFIX) ? $this->jcsV1 : $this->legacyV0, $storedHash);
    }

    public function forStorage(bool $writeJcsV1 = true): string
    {
        return $writeJcsV1 ? $this->jcsV1 : $this->legacyV0;
    }

    public function forActor(string $accountId): self
    {
        return new self(self::actorHash($accountId, $this->jcsV1), self::actorHash($accountId, $this->legacyV0));
    }

    public static function actorHash(string $accountId, string $wireHash): string
    {
        $prefix = str_starts_with($wireHash, self::JCS_V1_PREFIX) ? self::JCS_V1_PREFIX : '';

        return $prefix.hash('sha256', $accountId."\0".$wireHash);
    }
}
