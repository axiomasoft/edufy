<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Jobs;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\SchoolMinistryHistory;
use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final readonly class BuildAnnualContingentSnapshotJob
{
    public const string KIND = 'annual_contingent';

    private const int LEASE_SECONDS = 60;

    /** Production lease is 60s; GOVERNMENT_REPORTING_LEASE_SECONDS shortens it for kill/restart tests only (>= 1). */
    private static function leaseSeconds(): int
    {
        $override = getenv('GOVERNMENT_REPORTING_LEASE_SECONDS');

        return is_string($override) && preg_match('/^[0-9]+$/', $override) === 1 && (int) $override >= 1 ? (int) $override : self::LEASE_SECONDS;
    }

    public function __construct(
        private ContingentSnapshotBuilder|\Closure|null $builder = null,
        private JurisdictionFilter|\Closure|null $jurisdiction = null,
    ) {
        GovernmentAdmission::require('government.school.contingent_projection');
    }

    /** Legacy trusted local entry: admit durably, then advance that request through bounded school transactions. */
    public function handle(string $snapshotDate): int
    {
        $generation = app(DispatchAnnualContingentSnapshot::class)->dispatch('annual:'.$snapshotDate, $snapshotDate);
        $count = 0;
        while ($generation->refresh()->status !== 'complete') {
            $step = $this->workNext($generation->id);
            if ($step === null) {
                break;
            }
            $count += $step;
        }

        return $count;
    }

    /** Production polling never creates work. One invocation advances at most one intended school. */
    public function workNext(?string $requestId = null): ?int
    {
        GovernmentAdmission::require('government.school.contingent_projection');
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Annual worker must run outside a SQL transaction.');
        }

        return app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($requestId): ?int {
            $generation = $this->claim($requestId);
            if ($generation === null) {
                return null;
            }
            try {
                $schools = $this->schoolSnapshot($generation);
                $after = $generation->checkpoint['last_school'] ?? null;
                if ($after !== null && ! in_array($after, $schools, true)) {
                    throw new \LogicException('Annual checkpoint is outside its persisted membership. Retain generation custody.');
                }
                foreach ($schools as $schoolId) {
                    if ($after !== null && strcmp($schoolId, $after) <= 0) {
                        continue;
                    }
                    $this->renew($generation);
                    $ministry = $generation->annual_jurisdictions_snapshot[$schoolId];
                    // The builder reads School, attestation and Platform before any local delivery/generation lock.
                    $snapshot = $this->builder()->prepareAnnual($schoolId, $generation->window_from->toDateString(), ministryId: $ministry);
                    $this->assertComplete($snapshot, $ministry);
                    DB::transaction(function () use ($generation, $snapshot, $schoolId, $ministry): void {
                        $this->lockLease($generation);
                        $stored = $this->builder()->storePreparedAnnual($snapshot);
                        $this->assertComplete($stored, $ministry);
                        // Even a slow insert/unique-key wait must still own a live token at the end of this transaction.
                        $this->renew($generation, ['last_school' => $schoolId]);
                    });
                    if ($schoolId === $schools[array_key_last($schools)]) {
                        $this->finalize($generation, $schools);
                    } elseif ($this->leaseQuery($generation)->update(['lease_expires_at' => null]) !== 1) {
                        throw new AnnualGenerationLeaseLost('Annual generation yield lost its lease.');
                    }

                    return 1;
                }
                $this->finalize($generation, $schools);

                return 0;
            } catch (Throwable $e) {
                $this->leaseQuery($generation)->update(['last_error' => mb_substr($e::class.': '.$e->getMessage(), 0, 200), 'lease_expires_at' => null]);
                throw $e;
            }
        });
    }

    private function claim(?string $requestId): ?GovProjectionGeneration
    {
        return DB::transaction(function () use ($requestId): ?GovProjectionGeneration {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['government:annual_contingent:claim']);
            $open = GovProjectionGeneration::query()->where('kind', self::KIND)->where('status', 'building')->lockForUpdate()->first()
                ?? GovProjectionGeneration::query()->where('kind', self::KIND)->where('status', 'pending')->orderBy('id')->lockForUpdate()->first();
            if ($open === null || ($requestId !== null && $open->id !== $requestId)) {
                return null;
            }
            if ($open->annual_request_key === null || ! $open->window_from->equalTo($open->window_to)) {
                throw new \LogicException('Legacy annual intent needs owner resolution. Retain generation custody.');
            }
            if (GovProjectionGeneration::query()->whereKey($open->id)->whereIn('status', ['pending', 'building'])
                ->where(DB::raw("COALESCE(lease_expires_at, '-infinity'::timestamptz)"), '<=', DB::raw('clock_timestamp()'))
                ->update(['status' => 'building', 'lease_token' => (string) Str::uuid7(),
                    'lease_expires_at' => $this->leaseExpiry(), 'attempts' => DB::raw('attempts + 1')]) !== 1) {
                return null;
            }

            return $open->refresh();
        });
    }

    /** @return list<string> Government's dated jurisdiction scope, never a claimed global School roster. */
    private function schoolSnapshot(GovProjectionGeneration $generation): array
    {
        if ($generation->school_ids_snapshot !== null && $generation->annual_jurisdictions_snapshot !== null) {
            return $generation->school_ids_snapshot;
        }
        if ($generation->checkpoint !== null || $generation->school_ids_snapshot !== null || $generation->annual_jurisdictions_snapshot !== null) {
            throw new \LogicException('Annual progress has no intact jurisdiction snapshot. Retain generation custody; original membership requires owner resolution.');
        }
        $this->renew($generation);
        // One owner-local SQL read gives the complete applicable Government jurisdiction set at capture time.
        $date = $generation->window_from->toDateString();
        $rows = DB::table((new SchoolMinistryHistory)->getTable())->where('valid_from', '<=', $date)
            ->where(DB::raw("COALESCE(valid_to, 'infinity'::date)"), '>', $date)
            ->orderBy('school_id')->get(['school_id', 'ministry_id']);
        $jurisdictions = [];
        foreach ($rows as $row) {
            if (! is_string($row->school_id) || $row->school_id === '' || ! is_string($row->ministry_id) || isset($jurisdictions[$row->school_id])) {
                throw new \UnexpectedValueException('Annual jurisdiction membership is invalid or ambiguous.');
            }
            $jurisdictions[$row->school_id] = $row->ministry_id;
        }
        $schools = array_keys($jurisdictions);
        DB::transaction(function () use ($generation, $schools, $jurisdictions): void {
            $this->lockLease($generation);
            if ($this->leaseQuery($generation)->whereNull('school_ids_snapshot')->whereNull('annual_jurisdictions_snapshot')->update([
                'school_ids_snapshot' => json_encode($schools, JSON_THROW_ON_ERROR),
                'annual_jurisdictions_snapshot' => json_encode($jurisdictions, JSON_THROW_ON_ERROR),
                'lease_expires_at' => $this->leaseExpiry(),
            ]) !== 1) {
                throw new AnnualGenerationLeaseLost('Annual membership snapshot lost its lease.');
            }
        });
        // Keep the originally claimed token even if a successor takes over just after this commit.
        $generation->school_ids_snapshot = $schools;
        $generation->annual_jurisdictions_snapshot = $jurisdictions;

        return $schools;
    }

    private function assertComplete(GovSchoolContingentSnapshot $snapshot, string $ministry): void
    {
        if ($snapshot->ministry_id !== $ministry || $snapshot->completeness !== 'complete'
            || ($snapshot->source_provenance['contingent_counts']['completeness'] ?? null) !== 'complete'
            || ($snapshot->source_provenance['report_counts']['completeness'] ?? null) !== 'complete') {
            throw new \LogicException('Annual checkpoint requires complete source facts and the captured jurisdiction. Existing official snapshots are immutable; retain intent custody.');
        }
    }

    /** @param list<string> $schools */
    private function finalize(GovProjectionGeneration $generation, array $schools): void
    {
        DB::transaction(function () use ($generation, $schools): void {
            $this->lockLease($generation);
            $expected = $schools === [] ? null : ['last_school' => $schools[array_key_last($schools)]];
            if ($generation->fresh()->checkpoint !== $expected) {
                throw new \LogicException('Annual completion requires its entire intended membership checkpoint.');
            }
            if ($this->leaseQuery($generation)->update(['status' => 'complete', 'completed_at' => now('UTC'), 'last_error' => null, 'lease_expires_at' => null]) !== 1) {
                throw new AnnualGenerationLeaseLost('Annual finalize lost its lease.');
            }
        });
    }

    private function leaseQuery(GovProjectionGeneration $generation): Builder
    {
        return GovProjectionGeneration::query()->whereKey($generation->id)->where('kind', self::KIND)->where('status', 'building')
            ->where('lease_token', $generation->lease_token)->where('lease_expires_at', '>', DB::raw('clock_timestamp()'));
    }

    private function lockLease(GovProjectionGeneration $generation): void
    {
        if ($this->leaseQuery($generation)->lockForUpdate()->first() === null) {
            throw new AnnualGenerationLeaseLost('Annual generation no longer owns a live building lease.');
        }
    }

    private function leaseExpiry(): Expression
    {
        return DB::raw("clock_timestamp() + interval '".self::leaseSeconds()." seconds'");
    }

    private function renew(GovProjectionGeneration $generation, ?array $checkpoint = null): void
    {
        $values = ['lease_expires_at' => $this->leaseExpiry()];
        if ($checkpoint !== null) {
            $values['checkpoint'] = json_encode($checkpoint, JSON_THROW_ON_ERROR);
        }
        if ($this->leaseQuery($generation)->update($values) !== 1) {
            throw new AnnualGenerationLeaseLost('Annual checkpoint lost its lease.');
        }
    }

    private function builder(): ContingentSnapshotBuilder
    {
        return GovernmentAdmission::resolve($this->builder, ContingentSnapshotBuilder::class);
    }
}
