<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Lifecycle;

use LogicException;

final class StatementWriteGuard
{
    public function check(string $sql): void
    {
        if (! preg_match('/\b(?:update|delete\s+from|truncate(?:\s+table)?|merge\s+into)\s+(?:only\s+)?(?:"?[a-z_][a-z0-9_]*"?\.)?"?jrn_finalized_statement(?:s|_entries)\b/i', $sql)) {
            return;
        }
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === StatementRetentionPolicy::class && $frame['function'] === 'purge') {
                return;
            }
        }
        throw new LogicException('Finalized statement is immutable outside its archive lifecycle.');
    }
}
