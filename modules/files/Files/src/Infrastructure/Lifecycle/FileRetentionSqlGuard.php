<?php

declare(strict_types=1);

namespace Files\Infrastructure\Lifecycle;

use Files\Application\Hold;
use Files\Application\ReleaseHold;
use Files\Infrastructure\Erasure\FileErasureHandler;
use LogicException;

final readonly class FileRetentionSqlGuard
{
    public function check(string $sql): void
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;
        if (! preg_match('/^\s*(?:update|insert\s+into)\s+(?:only\s+)?(?:"?\w+"?\.)?"?att_files"?\b/i', $sql)) {
            return;
        }
        $update = preg_match('/^\s*update\b/i', $sql);
        $write = $update ? (preg_split('/\bwhere\b/i', $sql, 2) ?: [$sql])[0] : (preg_split('/\bvalues\b/i', $sql, 2) ?: [$sql])[0];
        $expires = preg_match('/\b(expires_at|bytes_purged_at)\b/i', $write);
        $hold = $update && preg_match('/\bretention_hold_(until|reason)\b/i', $write);
        if (! $expires && ! $hold) {
            return;
        }
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';
            if ($expires && in_array($class, [FileRetentionPolicy::class, FileErasureHandler::class, FileBytePurge::class, SubjectFileTombstone::class], true) || ! $expires && in_array($class, [Hold::class, ReleaseHold::class], true)) {
                return;
            }
        }
        throw new LogicException('File lifecycle fields require the retention runner or Hold/ReleaseHold contract.');
    }
}
