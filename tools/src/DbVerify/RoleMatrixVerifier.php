<?php

declare(strict_types=1);

namespace EdufyTools\DbVerify;

/**
 * Generates cross-schema isolation matrix probe pairs verifying SQLSTATE 42501 across owner schemas.
 */
final class RoleMatrixVerifier
{
    /**
     * @param  list<string>  $schemas
     * @return list<array{role: string, target_schema: string, expect_sqlstate: string}>
     */
    #[\NoDiscard]
    public static function buildMatrix(array $schemas): array
    {
        $probes = [];
        foreach ($schemas as $owner) {
            foreach ($schemas as $target) {
                if ($owner === $target) {
                    continue;
                }
                $probes[] = [
                    'role' => $owner.'_runtime',
                    'target_schema' => $target,
                    'expect_sqlstate' => '42501',
                ];
                $probes[] = [
                    'role' => $owner.'_worker',
                    'target_schema' => $target,
                    'expect_sqlstate' => '42501',
                ];
            }
        }

        return $probes;
    }
}
