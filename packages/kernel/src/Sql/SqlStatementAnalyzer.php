<?php

declare(strict_types=1);

namespace Edufy\Kernel\Sql;

final class SqlStatementAnalyzer
{
    #[\NoDiscard]
    public static function analyze(string $sql): SqlStatementAnalysis
    {
        $clean = SqlLexer::stripCommentsAndLiterals($sql);
        $tables = PgTableReferenceScanner::scan($sql);
        $hasDestructiveDdl = preg_match('/\b(?:DROP\s+(?:TABLE|SCHEMA|DATABASE|INDEX)|TRUNCATE(?:\s+TABLE)?|DISABLE\s+ROW\s+LEVEL\s+SECURITY|NO\s+FORCE\s+ROW\s+LEVEL\s+SECURITY)\b/i', $clean) === 1;
        $hasSessionAdvisoryLock = preg_match('/\bpg_(?:try_)?advisory_(?:lock|lock_shared|unlock|unlock_shared|unlock_all)\s*\(/i', $clean) === 1;
        $hasZeroSeedHash = preg_match('/\bhashtextextended\s*\([^,]+,\s*0\s*\)/i', $clean) === 1;

        return new SqlStatementAnalysis(
            tables: $tables,
            hasDestructiveDdl: $hasDestructiveDdl,
            hasSessionAdvisoryLock: $hasSessionAdvisoryLock,
            hasZeroSeedHash: $hasZeroSeedHash,
        );
    }
}
