<?php

declare(strict_types=1);

namespace Edufy\Wire\Testing;

use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\StoredOutcome;

/** Testing-only registry shared by the php -S workers of a DoubleServer (one JSON file per record in the run directory). */
final class FileIdempotencyRegistry implements IdempotencyRegistry
{
    public function __construct(private readonly string $dir)
    {
        is_dir($dir) || mkdir($dir, 0700, true);
    }

    public function find(string $caller, string $operationId): ?StoredOutcome
    {
        $file = $this->file($caller, $operationId);
        if (! is_file($file)) {
            return null;
        }
        $r = json_decode((string) file_get_contents($file), false);

        return new StoredOutcome($r->hash, $r->status, (array) $r->body, $r->authorization_binding ?? null); // nested JSON objects stay objects
    }

    public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void
    {
        $file = $this->file($caller, $operationId);
        $h = fopen($file, 'x');
        if ($h !== false) {
            fwrite($h, (string) json_encode(['hash' => $outcome->inputHash, 'status' => $outcome->status, 'body' => $outcome->body, 'authorization_binding' => $outcome->authorizationBinding, 'retention_days' => $retentionDays]));
            fclose($h);
        }
    }

    private function file(string $caller, string $operationId): string
    {
        return $this->dir.'/'.hash('sha256', $caller."\0".$operationId).'.json';
    }
}
