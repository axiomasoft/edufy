<?php

declare(strict_types=1);

namespace Platform\Application\Lifecycle;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Durable command registry. Same operation and input returns the stored outcome; a different input conflicts. */
final readonly class LifecycleIdempotency
{
    /** @param array<string, mixed> $scope @param array<string, mixed> $payload */
    public function hash(string $operation, array $scope, array $payload, ?int $expectedRevision): string
    {
        $canonical = static function (mixed $value) use (&$canonical): mixed {
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value);
                }

                return array_map($canonical, $value);
            }

            return $value;
        };

        return hash('sha256', (string) json_encode($canonical([
            'operation' => $operation,
            'scope' => $scope,
            'payload' => $payload,
            'expected_revision' => $expectedRevision,
        ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, mixed>|null */
    public function recall(string $caller, string $operationId, string $hash): ?array
    {
        $row = DB::table('lifecycle_operations')->where('caller_service', $caller)->where('operation_id', $operationId)->first();
        if ($row === null) {
            return null;
        }
        if (! hash_equals((string) $row->input_hash, $hash)) {
            throw new WireException(ErrorCode::IdempotencyConflict);
        }
        $decoded = json_decode((string) $row->response, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $response */
    public function store(string $caller, string $operationId, string $hash, array $response): void
    {
        DB::table('lifecycle_operations')->insert([
            'id' => (string) Str::uuid(),
            'caller_service' => $caller,
            'operation_id' => $operationId,
            'input_hash' => $hash,
            'response' => json_encode($response, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
