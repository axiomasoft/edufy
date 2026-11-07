<?php

declare(strict_types=1);

namespace Government\Domain\Reporting;

use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Showcase\GovContingentColumnAllowlist;
use Illuminate\Support\Str;
use LogicException;

/** Validates an internal qualified-source result. Hashes establish bindings, never authority by themselves. */
final class AnnualReportProof
{
    public static function canonical(mixed $value): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value, SORT_STRING);
                }

                return array_map($sort, $value);
            }

            return $value;
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function digest(mixed $value): string
    {
        return 'sha256:'.hash('sha256', self::canonical($value));
    }

    public static function manifest(array $m, GovProjectionGeneration $g, JurisdictionAuthorityCut $j, array $jurisdictions): void
    {
        foreach (['session_id', 'source_epoch', 'cut_id'] as $key) {
            if (! is_string($m[$key] ?? null) || ! Str::isUuid($m[$key])) {
                throw new LogicException('Annual source session/cut is unknown.');
            }
        }
        new JurisdictionAuthorityCut($m['source_epoch'], $m['initial_cursor'] ?? '');
        new JurisdictionAuthorityCut($m['source_epoch'], $m['final_cursor'] ?? '');
        $h0 = $m['initial_cursor'];
        $h1 = $m['final_cursor'];
        if (strlen($h0) > strlen($h1) || (strlen($h0) === strlen($h1) && strcmp($h0, $h1) > 0)) {
            throw new LogicException('Annual source cut is reversed.');
        }
        foreach (['selection_hash', 'registration_hash', 'roster_digest', 'aggregate_digest', 'coverage_digest', 'output_digest'] as $key) {
            if (preg_match('/^sha256:[a-f0-9]{64}$/D', $m[$key] ?? '') !== 1) {
                throw new LogicException('Annual source manifest digest is unknown.');
            }
        }
        if (($m['protocol'] ?? null) !== 'government_reporting_source/1' || ($m['consumer'] ?? null) !== 'government'
            || ($m['purpose'] ?? null) !== 'government.reporting.capture' || ($m['generation_id'] ?? null) !== $g->id
            || ($m['snapshot_date'] ?? null) !== $g->window_from->toDateString()
            || self::canonical($m['authority'] ?? null) !== self::canonical(['epoch' => $j->epoch, 'cursor' => $j->cursor])
            || ($m['authority_digest'] ?? null) !== self::digest($jurisdictions)
            || ($m['scope_count'] ?? null) !== count($jurisdictions)
            || ($m['scan_through_cursor'] ?? null) !== $h1
            || ($m['coverage'] ?? null) !== 'complete' || ($m['roster'] ?? null) !== 'complete'
            || ($m['authority_reconciliation'] ?? null) !== 'complete'
            || ($m['datasets'] ?? null) !== ['academic_year', 'contingent_counts', 'report_counts', 'gia']
            || ($m['status'] ?? null) !== 'sealed') {
            throw new LogicException('Annual complete source/authority manifest is unavailable or mismatched.');
        }
    }

    /** Stable official content/proof identity excludes submission and observation time. */
    public static function basis(GovSchoolContingentSnapshot $row): array
    {
        $data = $row->attributesToArray();
        foreach (array_keys($data) as $column) {
            GovContingentColumnAllowlist::assertAllowed($column);
        }
        foreach (['id', 'created_at', 'updated_at', 'submitted_at'] as $key) {
            unset($data[$key]);
        }
        foreach ($data['source_provenance'] ?? [] as $form => $meta) {
            foreach (['as_of', 'computed_at', 'observed_at', 'generation'] as $key) {
                unset($meta[$key]);
            }
            $data['source_provenance'][$form] = $meta;
        }

        return $data;
    }

    public static function snapshot(GovSchoolContingentSnapshot $row, array $m, string $school, string $ministry): void
    {
        $basis = $row->source_provenance['annual_basis'] ?? [];
        if ($row->school_id !== $school || $row->ministry_id !== $ministry
            || $row->snapshot_date->toDateString() !== $m['snapshot_date'] || $row->completeness !== 'complete'
            || ($basis['source_epoch'] ?? null) !== $m['source_epoch'] || ($basis['source_cursor'] ?? null) !== $m['final_cursor']
            || ($basis['registration_hash'] ?? null) !== $m['registration_hash']
            || ($basis['coverage_digest'] ?? null) !== $m['coverage_digest']
            || ($basis['datasets'] ?? null) !== $m['datasets'] || ($basis['completeness'] ?? null) !== 'complete') {
            throw new LogicException('Annual staged bundle lacks exact complete source coverage.');
        }
        foreach (['contingent_counts', 'report_counts'] as $form) {
            if (($row->source_provenance[$form]['completeness'] ?? null) !== 'complete') {
                throw new LogicException('Annual staged bundle is incomplete.');
            }
        }
        self::basis($row);
    }

    public static function receipt(array $receipt, array $manifest, string $digest, int $count): void
    {
        $expected = $manifest;
        unset($expected['status']);
        if (($receipt['manifest_digest'] ?? null) !== self::digest($expected)
            || ($receipt['session_id'] ?? null) !== $manifest['session_id']
            || ($receipt['generation_id'] ?? null) !== $manifest['generation_id']
            || ($receipt['output_digest'] ?? null) !== $digest || $digest !== $manifest['output_digest']
            || ($receipt['scope_count'] ?? null) !== $count || $count !== $manifest['scope_count']
            || ($receipt['verdict'] ?? null) !== 'match' || ($receipt['receipt_status'] ?? null) !== 'valid') {
            throw new LogicException('Annual full reconciliation receipt is missing or mismatched.');
        }
    }
}
