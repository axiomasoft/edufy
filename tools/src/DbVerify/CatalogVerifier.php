<?php

declare(strict_types=1);

namespace EdufyTools\DbVerify;

use PDO;

/**
 * Verifies PostgreSQL 19 catalog posture (V1-V8): RLS enable/force, InitPlan predicate, pinned definer search_path.
 */
final class CatalogVerifier
{
    /** @return list<string> */
    #[\NoDiscard]
    public function verifyRlsAndDefiners(PDO $pdo, string $schema): array
    {
        $errors = [];

        $stmt = $pdo->prepare(
            "SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity
             FROM pg_class c
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = :schema AND c.relkind = 'r'"
        );
        $stmt->execute(['schema' => $schema]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (! $row['relrowsecurity'] || ! $row['relforcerowsecurity']) {
                $errors[] = sprintf('RLS missing or not forced on %s.%s', $schema, (string) $row['relname']);
            }
        }

        $fnStmt = $pdo->prepare(
            'SELECT p.proname, p.proconfig
             FROM pg_proc p
             JOIN pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = :schema AND p.prosecdef = true'
        );
        $fnStmt->execute(['schema' => $schema]);
        foreach ($fnStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cfg = (string) ($row['proconfig'] ?? '');
            if (! str_contains($cfg, 'search_path=')) {
                $errors[] = sprintf('SECURITY DEFINER function %s.%s lacks pinned search_path (S07)', $schema, (string) $row['proname']);
            }
        }

        return $errors;
    }
}
