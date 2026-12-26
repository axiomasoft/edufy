<?php

declare(strict_types=1);

namespace Billing\Tests\Unit\Cutover;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use LogicException;
use Tariffler\Core\Data\Ref;

/** Read-only rows for one school's enabled portal term and the owner's current authority heads. */
final class SchoolPortalCatalogConnection extends PostgresConnection
{
    public function __construct(private readonly Ref $school)
    {
        parent::__construct(null, config: ['name' => 'commerce', 'driver' => 'pgsql']);
    }

    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        return $callback($this);
    }

    public function statement($query, $bindings = []): bool
    {
        if ($query !== 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY') {
            throw new LogicException('Unexpected portal catalog statement: '.$query);
        }

        return true;
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        return match (true) {
            str_contains($query, 'clock_timestamp()') => [(object) ['now' => (new DateTimeImmutable)->format('Y-m-d\TH:i:s.uP')]],
            str_contains($query, 'from "trf_spaces"') => [(object) ['policy_epoch' => 1]],
            str_contains($query, 'from "trf_authority_heads"') => [(object) [
                'epoch' => in_array((new Ref('edufy', 'authority', 'billing_profile'))->key(), $bindings, true) ? 2 : 0,
                'observed_through' => 3, 'blocked' => false, 'stream_gap' => false,
            ]],
            str_contains($query, 'from "trf_assignment_revisions"') => in_array($this->school->key(), $bindings, true) && in_array('school_lesson', $bindings, true) ? [(object) [
                'id' => 'revision', 'assignment_id' => 'assignment', 'plan_version_id' => 'plan',
                'service_context' => 'school_lesson', 'funding_mode' => 'self_pay', 'priority' => 0,
                'included_basis_ref' => null, 'overage_basis_ref' => null, 'payer_ref' => null,
                'agreement_ref' => null, 'agreement_revision' => null, 'component_ref' => null,
            ]] : [],
            str_contains($query, 'from "trf_plan_versions"') => [(object) ['state' => 'published', 'draft_revision' => 1]],
            str_contains($query, 'from "trf_plan_terms"') && in_array('platform.school_portal', $bindings, true) => [(object) [
                'id' => 'term', 'feature_key' => 'platform.school_portal', 'feature_id' => 'portal',
                'definition_version' => 1, 'kind' => 'boolean', 'rule_state' => 'enabled', 'limit_minor' => null,
                'override_policy' => 'forbidden', 'origin_version_id' => 'plan', 'handler_id' => 'tariffler.builtin',
                'handler_version' => '1', 'config_schema_version' => '1', 'params_json' => null, 'meter_policy_ref' => null,
            ]],
            str_contains($query, 'from "trf_overrides"') => [],
            str_contains($query, 'from "trf_features"') => [(object) ['exists' => false]],
            default => throw new LogicException('Unexpected portal catalog query: '.$query),
        };
    }
}
