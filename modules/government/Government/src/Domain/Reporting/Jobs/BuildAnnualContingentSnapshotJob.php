<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Jobs;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Domain\Ministry\Services\JurisdictionAuthority;
use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\GovAnnualMember;
use Government\Domain\Models\GovAnnualStaging;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\SchoolMinistryHistory;
use Government\Domain\Reporting\AnnualReportProof;
use Government\Domain\Reporting\AnnualReportSource;
use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Government\Domain\Showcase\Services\JurisdictionFilter;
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
        RuntimeOwnerAdmission::requireFor('government.school.contingent_projection', null);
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
        RuntimeOwnerAdmission::requireFor('government.school.contingent_projection', null);
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Annual worker must run outside a SQL transaction.');
        }

        return app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($requestId): ?int {
            $release = DB::table('gov_annual_runs')->where('phase', 'published')->where('released', false)->first();
            if ($release !== null) {
                $this->source()->release($this->decode($release->manifest), $this->decode($release->receipt));
                DB::table('gov_annual_runs')->where('generation_id', $release->generation_id)->update(['released' => true]);
            }
            $generation = $this->claim($requestId);
            if ($generation === null) {
                return null;
            }
            try {
                $schools = $this->schoolSnapshot($generation);
                $run = DB::table('gov_annual_runs')->where('generation_id', $generation->id)->first();
                $cut = new JurisdictionAuthorityCut($run->authority_epoch, $run->authority_cursor);
                $manifest = $run->manifest === null ? $this->source()->manifest($generation, $cut, $generation->annual_jurisdictions_snapshot)
                    : $this->decode($run->manifest);
                AnnualReportProof::manifest($manifest, $generation, $cut, $generation->annual_jurisdictions_snapshot);
                $this->source()->assertCurrent($manifest);
                if ($run->phase === 'manifest') {
                    $this->fenced($generation, $cut, function () use ($generation, $manifest): void {
                        DB::table('gov_annual_runs')->where('generation_id', $generation->id)->update([
                            'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR), 'phase' => 'staging',
                        ]);
                    });

                    return $this->yieldLease($generation, 0);
                }
                if ($run->phase === 'staging') {
                    foreach ($schools as $schoolId) {
                        if ($this->inSchool($schoolId, fn () => GovAnnualStaging::query()->where('generation_id', $generation->id)->where('gov_annual_staging.school_id', $schoolId)->exists())) {
                            continue;
                        }
                        $snapshot = $this->source()->snapshot($manifest, $schoolId);
                        AnnualReportProof::snapshot($snapshot, $manifest, $schoolId, $generation->annual_jurisdictions_snapshot[$schoolId]);
                        $this->source()->assertCurrent($manifest);
                        $this->fenced($generation, $cut, function () use ($generation, $snapshot, $schoolId): void {
                            $this->inSchool($schoolId, fn () => GovAnnualStaging::query()->insert([
                                'generation_id' => $generation->id, 'school_id' => $schoolId,
                                'snapshot' => json_encode($snapshot->attributesToArray(), JSON_THROW_ON_ERROR),
                                'basis_digest' => AnnualReportProof::digest(AnnualReportProof::basis($snapshot)),
                            ]));
                            $this->renew($generation, ['phase' => 'staging', 'last_school' => $schoolId]);
                        });

                        return $this->yieldLease($generation, 1);
                    }
                    [$digest, $count] = $this->output($generation, $schools);
                    // Same session and digest on retry: a lost producer reply cannot move the cut.
                    $receipt = $this->source()->reconcile($manifest, $digest, $count);
                    AnnualReportProof::receipt($receipt, $manifest, $digest, $count);
                    $this->source()->assertCurrent($manifest);
                    $this->fenced($generation, $cut, function () use ($generation, $receipt): void {
                        DB::table('gov_annual_runs')->where('generation_id', $generation->id)->update([
                            'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR), 'phase' => 'official',
                        ]);
                    });

                    return $this->yieldLease($generation, 0);
                }
                if ($run->phase !== 'official') {
                    throw new \LogicException('Annual phase is unknown. Retain custody.');
                }
                [$digest, $count] = $this->output($generation, $schools);
                AnnualReportProof::receipt($this->decode($run->receipt), $manifest, $digest, $count);
                foreach ($schools as $schoolId) {
                    if ($this->inSchool($schoolId, fn () => GovAnnualMember::query()->where('generation_id', $generation->id)->where('gov_annual_members.school_id', $schoolId)->exists())) {
                        continue;
                    }
                    $stage = $this->inSchool($schoolId, fn () => GovAnnualStaging::query()->where('generation_id', $generation->id)->where('gov_annual_staging.school_id', $schoolId)->sole());
                    $snapshot = new GovSchoolContingentSnapshot($this->decode($stage->snapshot));
                    $this->fenced($generation, $cut, function () use ($generation, $snapshot, $stage, $schoolId): void {
                        $stored = $this->builder()->storePreparedAnnual($snapshot, $generation->id);
                        $this->inSchool($schoolId, fn () => GovAnnualMember::query()->insert(['generation_id' => $generation->id, 'school_id' => $schoolId,
                            'snapshot_id' => $stored->id, 'basis_digest' => $stage->basis_digest]));
                        $this->renew($generation, ['phase' => 'official', 'last_school' => $schoolId]);
                    });

                    return $this->yieldLease($generation, 1);
                }
                $this->finalize($generation, $schools, $cut, $manifest, $run);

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
            if (! DB::table('gov_annual_runs')->where('generation_id', $generation->id)->exists()) {
                throw new \LogicException('Legacy annual progress has no proven authority cut. Retain custody.');
            }

            return $generation->school_ids_snapshot;
        }
        if ($generation->checkpoint !== null || $generation->school_ids_snapshot !== null || $generation->annual_jurisdictions_snapshot !== null) {
            throw new \LogicException('Annual progress has no intact jurisdiction snapshot. Retain generation custody; original membership requires owner resolution.');
        }
        $this->renew($generation);
        $cut = app(JurisdictionAuthority::class)->capture();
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
        app(JurisdictionAuthority::class)->withCurrentCut($cut, function () use ($generation, $schools, $jurisdictions, $cut): void {
            $this->lockLease($generation);
            if ($this->leaseQuery($generation)->whereNull('school_ids_snapshot')->whereNull('annual_jurisdictions_snapshot')->update([
                'school_ids_snapshot' => json_encode($schools, JSON_THROW_ON_ERROR),
                'annual_jurisdictions_snapshot' => json_encode($jurisdictions, JSON_THROW_ON_ERROR),
                'lease_expires_at' => $this->leaseExpiry(),
            ]) !== 1) {
                throw new AnnualGenerationLeaseLost('Annual membership snapshot lost its lease.');
            }
            $date = $generation->window_from->toDateString();
            DB::table('gov_annual_publications')->insertOrIgnore(['snapshot_date' => $date]);
            $head = DB::table('gov_annual_publications')->where('snapshot_date', $date)->value('generation_id');
            DB::table('gov_annual_runs')->insert(['generation_id' => $generation->id, 'snapshot_date' => $date,
                'authority_epoch' => $cut->epoch, 'authority_cursor' => $cut->cursor, 'base_generation_id' => $head]);
        });
        // Keep the originally claimed token even if a successor takes over just after this commit.
        $generation->school_ids_snapshot = $schools;
        $generation->annual_jurisdictions_snapshot = $jurisdictions;

        return $schools;
    }

    /** @param list<string> $schools */
    private function finalize(GovProjectionGeneration $generation, array $schools, JurisdictionAuthorityCut $cut, array $manifest, object $run): void
    {
        $this->source()->assertCurrent($manifest);
        app(JurisdictionAuthority::class)->withCurrentCut($cut, function () use ($generation, $schools, $run): void {
            $this->lockLease($generation);
            $members = DB::table('gov_annual_members')->where('generation_id', $generation->id)->orderBy('school_id')->pluck('school_id')->all();
            if ($members !== $schools) {
                throw new \LogicException('Annual publication requires the exact entire manifest membership.');
            }
            $head = DB::table('gov_annual_publications')->where('snapshot_date', $run->snapshot_date)->lockForUpdate()->sole();
            if ($head->generation_id !== $run->base_generation_id) {
                throw new \LogicException('Annual publication head changed; retain reconciled custody.');
            }
            DB::table('gov_annual_runs')->where('generation_id', $generation->id)->update(['phase' => 'published']);
            if ($this->leaseQuery($generation)->update(['status' => 'complete', 'completed_at' => now('UTC'), 'published_at' => now('UTC'), 'last_error' => null]) !== 1) {
                throw new AnnualGenerationLeaseLost('Annual finalize lost its lease.');
            }
            DB::table('gov_annual_publications')->where('snapshot_date', $run->snapshot_date)->update(['generation_id' => $generation->id]);
            // Expiry can pass during head/unique-key waits. Roll back the entire head/complete transaction.
            if (DB::table('gov_projection_generations')->where('id', $generation->id)
                ->where('lease_token', $generation->lease_token)->where('lease_expires_at', '>', DB::raw('clock_timestamp()'))->count() !== 1) {
                throw new AnnualGenerationLeaseLost('Annual publication lease expired.');
            }
        });
    }

    private function output(GovProjectionGeneration $generation, array $schools): array
    {
        $hash = hash_init('sha256');
        $seen = [];
        foreach (DB::table('gov_annual_staging')->where('generation_id', $generation->id)->orderBy('school_id')->cursor() as $row) {
            $snapshot = new GovSchoolContingentSnapshot($this->decode($row->snapshot));
            $digest = AnnualReportProof::digest(AnnualReportProof::basis($snapshot));
            if ($digest !== $row->basis_digest) {
                throw new \LogicException('Annual staged content digest mismatch.');
            }
            $seen[] = $row->school_id;
            hash_update($hash, AnnualReportProof::canonical(['school_id' => $row->school_id, 'basis_digest' => $digest])."\n");
        }
        if ($seen !== $schools) {
            throw new \LogicException('Annual reconciliation requires exact scope with no missing/extra staged schools.');
        }

        return ['sha256:'.hash_final($hash), count($seen)];
    }

    private function fenced(GovProjectionGeneration $generation, JurisdictionAuthorityCut $cut, \Closure $write): void
    {
        app(JurisdictionAuthority::class)->withCurrentCut($cut, function () use ($generation, $write): void {
            $this->lockLease($generation);
            $write();
            $this->renew($generation);
        });
    }

    private function yieldLease(GovProjectionGeneration $generation, int $count): int
    {
        if ($this->leaseQuery($generation)->update(['lease_expires_at' => null]) !== 1) {
            throw new AnnualGenerationLeaseLost('Annual generation yield lost its lease.');
        }

        return $count;
    }

    private function decode(?string $json): array
    {
        return json_decode($json ?? 'null', true, flags: JSON_THROW_ON_ERROR) ?? throw new \LogicException('Annual proof is unknown.');
    }

    private function source(): AnnualReportSource
    {
        return app(AnnualReportSource::class);
    }

    private function inSchool(string $schoolId, \Closure $read): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), $read);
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
        return RuntimeOwnerAdmission::resolveCollaborator($this->builder, ContingentSnapshotBuilder::class);
    }
}
