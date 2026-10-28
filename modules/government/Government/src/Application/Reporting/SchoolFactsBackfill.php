<?php

declare(strict_types=1);

namespace Government\Application\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use Government\Domain\Models\GovSchoolFactBackfill;
use Government\Infrastructure\SchoolFacts\SchoolFactInputs;
use Government\Infrastructure\SchoolFacts\SchoolSourceCoverage;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Each request is durable before IO; the facts and completion checkpoint commit together. */
final readonly class SchoolFactsBackfill
{
    public function __construct(private WireClient $client, private SchoolFactInputs $inputs, private TenantContext $tenant, private ContractCatalog $contracts) {}

    public function run(array $request, bool $refresh = false): string
    {
        if ($this->contracts->validator()->validate($request, SchemaValidator::BASE.'school/http/v1/facts.read.request.schema.json#/properties/payload') !== []) {
            throw new LogicException('Invalid school facts backfill request.');
        }
        $school = $request['school_id'];
        $this->tenant->assertKey(new TenantKey('school', $school));
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('School facts backfill must run outside a SQL transaction.');
        }
        ksort($request);
        $hash = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
        GovSchoolFactBackfill::query()->insertOrIgnore([
            'school_id' => $school, 'request_hash' => $hash, 'operation_id' => CallContext::uuid(),
            'request' => json_encode($request, JSON_THROW_ON_ERROR), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $query = fn () => GovSchoolFactBackfill::query()->where('gov_school_fact_backfills.school_id', $school)->where('request_hash', $hash);
        $intent = $query()->sole();
        if ($intent->completed_at !== null && ! $refresh && $this->complete($request)) {
            return 'complete';
        }
        // A refresh or a newer incomplete delivery reopens the durable intent before owner IO.
        // Failure leaves it retryable with the original operation ID and without losing the local envelope.
        $query()->update(['completed_at' => null, 'updated_at' => now('UTC')]);
        $result = $this->client->call('school.facts.read', $request, new CallContext($intent->operation_id, $intent->operation_id,
            ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'government.facts.backfill']));
        $answer = $result->ok() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($answer)) {
            throw new CapabilityUnavailable('government.school.facts.backfill', 'school', 'wire:'.($result->error->value ?? 'contract_violation'));
        }
        $from = $request['day'] ?? $request['date'] ?? $request['year_start'];
        $to = $request['day'] ?? $request['date'] ?? $request['snapshot_date'];
        $meta = $answer['meta'] ?? [];
        if (($meta['school_id'] ?? null) !== $school || ($meta['form'] ?? null) !== $request['form']
            || ($meta['period']['from'] ?? null) !== $from || ($meta['period']['to'] ?? null) !== $to
            || ($request['form'] === 'daily_dashboard' && ($meta['suppression']['min_cell'] ?? null) !== $request['min_cell'])
            || ($request['form'] === 'academic_year' && $answer['facts'] !== null && ($answer['facts']['starts_on'] ?? '') > $to)) {
            throw new LogicException('School facts backfill response does not match its request.');
        }

        return DB::transaction(function () use ($answer, $query, $request): string {
            $outcome = $this->inputs->remember($answer);
            $complete = $this->complete($request);
            $query()->update(['completed_at' => $complete ? now('UTC') : null, 'updated_at' => now('UTC')]);

            return $complete ? $outcome : 'partial';
        });
    }

    private function complete(array $request): bool
    {
        $from = $request['day'] ?? $request['date'] ?? $request['year_start'];
        $to = $request['day'] ?? $request['date'] ?? $request['snapshot_date'];
        try {
            $result = $this->inputs->read($request['school_id'], $request['form'], $from, $to);
        } catch (CapabilityUnavailable) {
            return false;
        }

        return SchoolSourceCoverage::proves($result['meta'], $request['school_id'], $request['form'], $from, $to)
            && ($request['form'] !== 'daily_dashboard' || $result['meta']['suppression']['min_cell'] >= $request['min_cell'])
            && ($request['form'] !== 'report_counts' || isset($result['facts']['gia_participants_count'], $result['facts']['gia_passed_count']));
    }
}
