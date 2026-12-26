<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Collectors;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * Collects RLS enable/force declarations and flags RLS weakenings (S08/S14).
 *
 * @implements Collector<String_, list<array{kind: string, line: int, snippet: string}>>
 */
final class RlsMigrationCollector implements Collector
{
    public function getNodeType(): string
    {
        return String_::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $file = $scope->getFile();
        if (! str_contains($file, '/database/migrations/')) {
            return null;
        }
        $sql = $node->value;
        if (! str_contains(strtoupper($sql), 'ROW LEVEL SECURITY') && ! str_contains(strtoupper($sql), 'POLICY') && ! str_contains(strtoupper($sql), 'BYPASSRLS')) {
            return null;
        }

        $hits = [];
        $patterns = [
            'DISABLE_RLS' => '/\bDISABLE\s+ROW\s+LEVEL\s+SECURITY\b/i',
            'NO_FORCE_RLS' => '/\bNO\s+FORCE\s+ROW\s+LEVEL\s+SECURITY\b/i',
            'DROP_POLICY' => '/\bDROP\s+POLICY\b/i',
            'BYPASSRLS' => '/\bBYPASSRLS\b/i',
            'GRANT_PUBLIC' => '/\bGRANT\b.+\bTO\s+PUBLIC\b/i',
            'ENABLE_RLS' => '/\bENABLE\s+ROW\s+LEVEL\s+SECURITY\b/i',
            'FORCE_RLS' => '/\bFORCE\s+ROW\s+LEVEL\s+SECURITY\b/i',
        ];
        foreach ($patterns as $kind => $regex) {
            if (preg_match($regex, $sql) === 1) {
                $hits[] = [
                    'kind' => $kind,
                    'line' => $node->getStartLine(),
                    'snippet' => substr(trim($sql), 0, 120),
                ];
            }
        }

        return $hits === [] ? null : $hits;
    }
}
