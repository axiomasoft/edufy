<?php

declare(strict_types=1);

namespace Government\Infrastructure\SchoolFacts;

/** School authenticates the source attestations; Government checks their exact binding before selection. */
final class SchoolSourceCoverage
{
    public static function proves(array $meta, string $schoolId, string $form, string $from, string $to): bool
    {
        if (($meta['school_id'] ?? null) !== $schoolId || ($meta['form'] ?? null) !== $form
            || ($meta['period']['from'] ?? null) !== $from || ($meta['period']['to'] ?? null) !== $to
            || ($meta['completeness'] ?? null) !== 'complete' || ($meta['as_of'] ?? null) === null
            || ($meta['generation'] ?? 0) < 1 || ! preg_match('/^sha256:[0-9a-f]{64}$/D', $meta['revision'] ?? '')) {
            return false;
        }
        $required = match ($form) {
            'daily_dashboard' => ['journal', 'contingent', 'school_org'],
            'contingent_counts' => ['contingent', 'school_org'],
            'report_counts' => ['journal', 'contingent', 'school_org'],
            default => [],
        };
        foreach ($required as $source) {
            $proof = $meta['source_coverage'][$source] ?? [];
            if (($proof['completeness'] ?? null) !== 'complete' || ($proof['school_id'] ?? null) !== $schoolId
                || ($proof['period']['from'] ?? null) !== $from || ($proof['period']['to'] ?? null) !== $to
                || ($proof['facts_revision'] ?? null) !== $meta['revision']
                || ! preg_match('/^sha256:[0-9a-f]{64}$/D', $proof['source_revision'] ?? '')) {
                return false;
            }
        }

        return true;
    }
}
