<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Messaging;

use Analytics\Contracts\SchoolFactsPublication;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\CarrierScope;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Contract-validated aggregate facts, appended on the projection's connection and transaction. */
final readonly class SchoolFactsPublisher implements SchoolFactsPublication
{
    public const string NAME = 'analytics.school_facts.published';

    public function __construct(private TenantContext $tenant, private ContractCatalog $contracts) {}

    /** @param array{facts: mixed, meta: array<string, mixed>} $result */
    public function publish(array $result): void
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('School facts publication requires the projection transaction.');
        }
        $schoolId = $result['meta']['school_id'] ?? null;
        if (! is_string($schoolId)) {
            throw new LogicException('School facts publication requires a school.');
        }
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        // PHP's empty arrays encode as lists; count maps must remain JSON objects on both boundaries.
        if (is_array($result['facts'])) {
            foreach (['students_active_by_class', 'students_by_grade'] as $field) {
                if (($result['facts'][$field] ?? null) === []) {
                    $result['facts'][$field] = new \stdClass;
                }
            }
            if (is_array($result['facts']['staff_by_category'] ?? null)) {
                $result['facts']['staff_by_category'] = array_map(
                    static fn (mixed $map): mixed => $map === [] ? new \stdClass : $map,
                    $result['facts']['staff_by_category'],
                );
            }
        }
        $now = now('UTC');
        $id = (string) Str::uuid7();
        $event = [
            'event_id' => $id, 'name' => self::NAME, 'version' => 1, 'producer' => 'school',
            'occurred_at' => $now->toRfc3339String(), 'correlation_id' => null, 'causation_id' => null,
            'scope' => ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => self::NAME],
            'aggregate_id' => null, 'revision' => null, 'payload' => $result,
        ];
        if ($this->contracts->validator()->validate($event, SchemaValidator::BASE.'school/events/'.self::NAME.'/v1.schema.json') !== []) {
            throw new LogicException('School facts publication violates its event contract.');
        }
        DB::table('carrier_outbox')->insert([
            'id' => $id, 'name' => self::NAME, 'schema_version' => 1, 'owner_module' => 'analytics',
            'actor_type' => 'system', 'actor_id' => null,
            'payload' => json_encode($result, JSON_THROW_ON_ERROR), 'occurred_at' => $now,
            'next_attempt_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ] + CarrierScope::columns($this->tenant->key()));
    }
}
