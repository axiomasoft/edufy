<?php

declare(strict_types=1);

namespace Analytics\Application\Government;

use Analytics\Contracts\GovernmentSchoolFactsFeed;
use Analytics\Contracts\SchoolFactsPublication;
use Analytics\Domain\Models\SchoolFactPublication;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Replay known owner facts; a publication checkpoint never attests complete source history. */
final readonly class HistoricalSchoolFacts
{
    public function __construct(
        private TenantContext $tenant,
        private ContractCatalog $contracts,
        private GovernmentSchoolFactsFeed $facts,
        private SchoolFactsPublication $publisher,
    ) {}

    public function validate(array $request): void
    {
        if ($this->contracts->validator()->validate($request, SchemaValidator::BASE.'school/http/v1/facts.read.request.schema.json#/properties/payload') !== []) {
            throw new InvalidArgumentException('A school facts request is required.');
        }
        $day = $request['day'] ?? $request['date'] ?? $request['snapshot_date'];
        if ($day >= CarbonImmutable::now('UTC')->toDateString()
            || ($request['year_start'] ?? $day) > $day) {
            throw new InvalidArgumentException('Only historical dates and ordered periods may be replayed.');
        }
    }

    /** @return array{outcome: string, completeness: string} */
    public function run(array $request, bool $refresh = false): array
    {
        $this->validate($request);
        $school = $request['school_id'];
        $this->tenant->assertKey(new TenantKey('school', $school));
        ksort($request);
        $hash = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $school, $hash, $refresh): array {
            SchoolFactPublication::query()->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'school_id' => $school, 'request_hash' => $hash,
                'request' => json_encode($request, JSON_THROW_ON_ERROR), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $checkpoint = SchoolFactPublication::query()->where('school_id', $school)->where('request_hash', $hash)->lockForUpdate()->sole();
            if ($checkpoint->published_at !== null && ! $refresh) {
                return ['outcome' => 'skipped', 'completeness' => $checkpoint->result_meta['completeness']];
            }
            // These feed methods read school-owned local data only. Never run the cross-owner daily job here.
            $result = match ($request['form']) {
                'daily_dashboard' => $this->facts->daily($school, $request['day'], $request['min_cell']),
                'academic_year' => $this->facts->academicYear($school, $request['date']),
                'contingent_counts' => $this->facts->contingent($school, $request['snapshot_date'], $request['year_start']),
                'report_counts' => $this->facts->report($school, $request['academic_year_id'], $request['snapshot_date'], $request['year_start']),
            };
            $this->publisher->publish($result);
            $checkpoint->update(['result_meta' => $result['meta'], 'published_at' => now('UTC')]);

            return ['outcome' => 'published', 'completeness' => $result['meta']['completeness']];
        });
    }
}
