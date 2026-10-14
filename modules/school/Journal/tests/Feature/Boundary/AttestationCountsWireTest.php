<?php

declare(strict_types=1);

use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Journal\Contracts\SchoolAttestationCountsReader;
use Journal\Tests\Feature\Marks\JournalFixture;

/** C2.2 producer boundary: school.school_attestation_counts_reader.counts (consumer: government), aggregates only. */
const ATTESTATION_BEARER = 'school-attestation-counts-bearer-0001';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'government', 'sha256' => hash('sha256', ATTESTATION_BEARER), 'testing' => true,
        'operations' => ['school.school_attestation_counts_reader.counts']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

function attestationCounts(string $scopeSchool, string $school, string $snapshot = '2026-06-30'): TestResponse
{
    return test()->withToken(ATTESTATION_BEARER)->postJson('/internal/v1/school-attestation-counts-reader/counts', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'school', 'owner' => 'school', 'id' => $scopeSchool, 'purpose' => 'school_attestation_counts_reader.counts'],
        'reason' => null, 'payload' => ['school_id' => $school, 'academic_year_id' => (string) Str::uuid7(), 'year_start' => '2025-09-01', 'snapshot_date' => $snapshot],
    ]);
}

it('answers the aggregate counts for the scoped school only', function (): void {
    $f = JournalFixture::make();
    $seen = [];
    app()->instance(SchoolAttestationCountsReader::class, new class($seen) implements SchoolAttestationCountsReader
    {
        public function __construct(private array &$seen) {}

        public function counts(string $schoolId, string $academicYearId, string $yearStart, string $snapshotDate): array
        {
            $this->seen[] = $schoolId;

            return ['gia_participants_count' => 12, 'gia_passed_count' => 11];
        }
    });
    $school = $f['school']->id;

    $ok = attestationCounts($school, $school);
    expect($ok->status())->toBe(200, (string) $ok->getContent())
        ->and($ok->json('data.result'))->toBe(['gia_participants_count' => 12, 'gia_passed_count' => 11])
        ->and(attestationCounts((string) Str::uuid7(), $school)->status())->toBe(403)
        ->and(attestationCounts($school, $school, 'not-a-date')->status())->toBe(422)
        ->and($seen)->toBe([$school]);
});
