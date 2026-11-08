<?php

declare(strict_types=1);

use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditEntryData;
use Analytics\Application\Ports\Commerce\CreditEntryType;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use Analytics\Application\Sources\BillingSource;
use Analytics\Application\Usage\ReadSchoolAiUsageSummary;
use Analytics\Infrastructure\Unavailable\Domain\AiSchoolAiUsageReader;
use Analytics\Tests\Support\SyntheticSchoolAiUsageReader;
use DateTimeImmutable;
use DateTimeInterface;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed on default AiSchoolAiUsageReader until external agentools and billium packages are wired', function (): void {
    $stub = new AiSchoolAiUsageReader;

    expect(fn () => $stub->readPeriod('school-1', '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z'))
        ->toThrow(CapabilityUnavailable::class);
});

it('preserves null burn rate and marks revision gaps or conflicts as unreconciled on the synthetic stub', function (): void {
    $aiReader = new SyntheticSchoolAiUsageReader;
    $billing = new BillingSource(
        ledger: new class implements CreditLedgerQuery
        {
            public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): iterable
            {
                return [
                    new CreditEntryData('e1', $accountId, null, 1, '0.0000', '0.0000', CreditEntryType::PlanGrant, new DateTimeImmutable('2026-10-10T10:00:00Z'), 'grant', 'g1'),
                ];
            }
        },
        accounts: new class implements CreditAccountResolver
        {
            public function resolve(CreditGateSubject $subject): ?string
            {
                return 'acc-1';
            }
        },
    );

    $coordinator = new ReadSchoolAiUsageSummary($aiReader, $billing);
    $schoolId = '0195f3c0-0000-7000-8000-000000000001';

    // Seed valid sequential revisions r1 -> r2 with duplicate r2 replay (same payload_hash).
    $aiReader->seedPeriodSnapshot($schoolId, [
        'school_id' => $schoolId,
        'from_utc' => '2026-10-01T00:00:00Z',
        'to_utc' => '2026-11-01T00:00:00Z',
        'coverage_status' => 'complete',
        'frontier_revision' => 2,
        'exact_total_runs' => 1,
        'known_subtotal' => [
            'runs_count' => 1,
            'tokens_in' => 120,
            'tokens_out' => 50,
            'latency_ms_total' => 350,
            'estimated_credits' => '1.2000',
            'confirmed_credits' => '1.2000',
            'provider_cost' => ['status' => 'unknown', 'amount' => null, 'currency' => null, 'basis' => null],
        ],
        'revisions' => [
            ['execution_id' => 'exec-1', 'revision' => 1, 'predecessor_revision' => null, 'tokens_in' => 100, 'tokens_out' => 40, 'payload_hash' => 'h1'],
            ['execution_id' => 'exec-1', 'revision' => 2, 'predecessor_revision' => 1, 'tokens_in' => 120, 'tokens_out' => 50, 'payload_hash' => 'h2'],
            ['execution_id' => 'exec-1', 'revision' => 2, 'predecessor_revision' => 1, 'tokens_in' => 120, 'tokens_out' => 50, 'payload_hash' => 'h2'],
        ],
    ]);

    $summary = $coordinator->summarize($schoolId, new DateTimeImmutable('2026-10-10'), '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z');
    expect($summary['coverage_status'])->toBe('complete')
        ->and($summary['reconciliation_status'])->toBe('reconciled')
        ->and($summary['burn_rate_percent'])->toBeNull()
        ->and($summary['exact_total_runs'])->toBe(1)
        ->and($summary['known_subtotal']['tokens_in'])->toBe(120);

    // Seed a revision gap (r4 without r3) -> must mark coverage_status and reconciliation_status as 'unreconciled' and exact_total_runs as null.
    $aiReader->seedPeriodSnapshot($schoolId, [
        'school_id' => $schoolId,
        'from_utc' => '2026-10-01T00:00:00Z',
        'to_utc' => '2026-11-01T00:00:00Z',
        'coverage_status' => 'complete',
        'frontier_revision' => 4,
        'exact_total_runs' => 1,
        'known_subtotal' => [
            'runs_count' => 1,
            'tokens_in' => 150,
            'tokens_out' => 60,
            'latency_ms_total' => 400,
            'estimated_credits' => '1.5000',
            'confirmed_credits' => '1.5000',
            'provider_cost' => ['status' => 'unknown', 'amount' => null, 'currency' => null, 'basis' => null],
        ],
        'revisions' => [
            ['execution_id' => 'exec-1', 'revision' => 1, 'predecessor_revision' => null, 'tokens_in' => 100, 'tokens_out' => 40, 'payload_hash' => 'h1'],
            ['execution_id' => 'exec-1', 'revision' => 4, 'predecessor_revision' => 3, 'tokens_in' => 150, 'tokens_out' => 60, 'payload_hash' => 'h4'],
        ],
    ]);

    $gapped = $coordinator->summarize($schoolId, new DateTimeImmutable('2026-10-10'), '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z');
    expect($gapped['coverage_status'])->toBe('unreconciled')
        ->and($gapped['reconciliation_status'])->toBe('unreconciled')
        ->and($gapped['exact_total_runs'])->toBeNull();
});
