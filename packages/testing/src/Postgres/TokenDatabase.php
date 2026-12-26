<?php

declare(strict_types=1);

namespace Edufy\Testing\Postgres;

use Edufy\Testing\TestResourceGuard;
use PDO;

/**
 * Provisions a run-owned worker database for parallel Pest/ParaTest execution (`TEST_TOKEN`).
 *
 * Each worker gets `<prefix>_<runId>_w<token>_test` carrying the exact parent run COMMENT marker,
 * so guarded cleanup removes all worker databases safely.
 */
final class TokenDatabase
{
    public static function token(): ?string
    {
        $token = getenv('TEST_TOKEN');
        if (! is_string($token) || preg_match('/^[0-9]+$/D', $token) !== 1) {
            return null;
        }

        return $token;
    }

    public static function isParallel(): bool
    {
        return self::token() !== null;
    }

    public static function ensureWorkerDatabase(string $host, string $port, string $user, string $password, string $database, string $marker, ?string $schema = null): void
    {
        $server = new PDO(
            "pgsql:host={$host};port={$port};dbname=postgres",
            $user,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        $stmt = $server->prepare("SELECT coalesce(shobj_description(oid, 'pg_database'), '') FROM pg_database WHERE datname = ?");
        $stmt->execute([$database]);
        $existing = $stmt->fetchColumn();
        if ($existing === false) {
            $quotedDb = self::quoteIdent($database);
            $quotedUser = self::quoteIdent($user);
            $server->exec("CREATE DATABASE {$quotedDb} OWNER {$quotedUser}");
            $server->exec("COMMENT ON DATABASE {$quotedDb} IS ".$server->quote($marker));
        } elseif ((string) $existing !== $marker) {
            throw new \RuntimeException("Worker database {$database} exists without marker {$marker}.");
        }
        $server = null;

        if ($schema !== null && $schema !== '') {
            $worker = new PDO(
                "pgsql:host={$host};port={$port};dbname={$database}",
                $user,
                $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $worker->exec('CREATE SCHEMA IF NOT EXISTS '.self::quoteIdent($schema));
            $worker = null;
        }
    }

    public static function ensureWorkerStorage(string $storageRoot, string $runId): void
    {
        $marker = $storageRoot.'/'.TestResourceGuard::STORAGE_MARKER_FILE;
        foreach (['framework/testing', 'framework/cache/data', 'framework/sessions', 'framework/views',
            'app/private', 'app/public', 'app/testing', 'logs', 'bootstrap/cache', 'env', 'trace'] as $dir) {
            $full = $storageRoot.'/'.$dir;
            if (! is_dir($full)) {
                mkdir($full, 0o777, true);
            }
        }
        if (! is_file($marker)) {
            file_put_contents($marker, $runId."\n");
        }
    }

    public static function expectedRunMarker(): string
    {
        return TestResourceGuard::runMarker();
    }

    private static function quoteIdent(string $name): string
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $name) !== 1) {
            throw new \RuntimeException("Unsafe PostgreSQL identifier '{$name}'.");
        }

        return '"'.$name.'"';
    }
}
