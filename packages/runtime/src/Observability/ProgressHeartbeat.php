<?php

declare(strict_types=1);

namespace Edufy\Runtime\Observability;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

final class ProgressHeartbeat
{
    public function __construct(private readonly ?string $path = null) {}

    public function beat(string $service, string $role, string $command, int $exitCode = 0, ?CarbonImmutable $now = null): void
    {
        if (! in_array($role, ['worker', 'scheduler'], true)) {
            throw new InvalidArgumentException('Progress heartbeat role must be worker or scheduler.');
        }

        $path = $this->pathFor($role);
        if (! $this->isLocalPath($path)) {
            throw new InvalidArgumentException('Progress heartbeat requires a local file path.');
        }

        $payload = json_encode([
            'service' => $service,
            'role' => $role,
            'command' => $command,
            'exit_code' => $exitCode,
            'updated_at' => ($now ?? CarbonImmutable::now())->toIso8601String(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $temporary = dirname($path).'/.edufy-progress-'.bin2hex(random_bytes(16));
        $file = @fopen($temporary, 'xb');
        if ($file === false) {
            throw new RuntimeException('Cannot create a temporary progress heartbeat file.');
        }

        try {
            try {
                $written = @fwrite($file, $payload);
            } finally {
                $closed = @fclose($file);
            }
            if ($written !== strlen($payload) || ! $closed || ! @rename($temporary, $path)) {
                throw new RuntimeException('Cannot write the progress heartbeat file.');
            }
        } catch (Throwable $e) {
            @unlink($temporary);

            throw $e;
        }
    }

    /** @return array{ok: bool, reason: string, age_seconds: ?int, payload: ?array} */
    public function check(string $expectedService, string $expectedRole, int $maxAgeSeconds, ?CarbonImmutable $now = null, int $maxFutureSkewSeconds = 5): array
    {
        $path = $this->pathFor($expectedRole);
        $contents = $this->isLocalPath($path) && @is_file($path) ? @file_get_contents($path) : false;
        $result = ['ok' => false, 'reason' => 'missing', 'age_seconds' => null, 'payload' => null];
        if ($contents === false) {
            return $result;
        }

        try {
            $payload = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $payload = null;
        }
        if (! is_array($payload)) {
            $result['reason'] = 'corrupt';

            return $result;
        }
        $result['payload'] = $payload;

        $reason = match (true) {
            ($payload['service'] ?? null) !== $expectedService => 'service_mismatch',
            ($payload['role'] ?? null) !== $expectedRole => 'role_mismatch',
            ($payload['exit_code'] ?? null) !== 0 => 'nonzero_exit',
            default => null,
        };
        if ($reason !== null) {
            $result['reason'] = $reason;

            return $result;
        }

        $updatedAt = $this->parseTimestamp($payload['updated_at'] ?? null);
        if ($updatedAt === null) {
            $result['reason'] = 'invalid_timestamp';

            return $result;
        }

        $age = $updatedAt->diffInSeconds($now ?? CarbonImmutable::now());
        $reason = match (true) {
            $age < -$maxFutureSkewSeconds => 'future_timestamp',
            $age > $maxAgeSeconds => 'stale',
            default => 'ok',
        };

        return ['ok' => $reason === 'ok', 'reason' => $reason, 'age_seconds' => (int) $age, 'payload' => $payload];
    }

    private function pathFor(string $role): string
    {
        $env = getenv('EDUFY_PROGRESS_PATH');

        return $this->path ?? (is_string($env) && $env !== '' ? $env : sys_get_temp_dir().'/edufy-progress-'.$role.'.json');
    }

    private function isLocalPath(string $path): bool
    {
        return $path !== '' && ! str_contains($path, "\0") && preg_match('/\A[a-z0-9+.-]+:\/\//i', $path) !== 1;
    }

    private function parseTimestamp(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)\z/', $value) !== 1) {
            return null;
        }

        try {
            $timestamp = CarbonImmutable::parse($value);
        } catch (InvalidArgumentException) {
            return null;
        }

        // The parser can normalize invalid calendar dates and report a warning instead of throwing.
        return CarbonImmutable::getLastErrors() === false ? $timestamp : null;
    }
}
