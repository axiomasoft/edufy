<?php

declare(strict_types=1);

namespace Government\Infrastructure\SchoolFacts;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use Government\Domain\Models\GovSchoolFactInput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/** A full school-owned envelope per school/form/period, never a merge of count maps. */
final readonly class SchoolFactInputs
{
    public function __construct(private TenantContext $tenant, private ContractCatalog $contracts) {}

    /** Validate using the owner's variant schema while preserving empty JSON maps. */
    public function validate(array $result): array
    {
        $schema = match ($result['meta']['form'] ?? null) {
            'daily_dashboard' => 'daily-facts',
            'academic_year' => 'academic-year-on',
            'contingent_counts' => 'contingent-counts',
            'report_counts' => 'report-counts',
            default => throw new LogicException('Unknown school facts form.'),
        };
        if (is_array($result['facts'] ?? null)) {
            foreach (['students_active_by_class', 'students_by_grade'] as $field) {
                if (($result['facts'][$field] ?? null) === []) {
                    $result['facts'][$field] = new \stdClass;
                }
            }
            if (is_array($result['facts']['staff_by_category'] ?? null)) {
                $result['facts']['staff_by_category'] = array_map(static fn ($map) => $map === [] ? new \stdClass : $map, $result['facts']['staff_by_category']);
            }
        }
        if ($this->contracts->validator()->validate($result, SchemaValidator::BASE.'school/http/v1/government-school-facts.'.$schema.'.response.schema.json#/properties/data/properties/result') !== []) {
            throw new LogicException('Invalid school facts envelope.');
        }
        $meta = $result['meta'];
        if ($meta['period']['from'] > $meta['period']['to']
            || (in_array($meta['form'], ['daily_dashboard', 'academic_year'], true) && $meta['period']['from'] !== $meta['period']['to'])) {
            throw new LogicException('Invalid school facts period.');
        }
        $this->tenant->assertKey(new TenantKey('school', $meta['school_id']));

        return $result;
    }

    public function remember(array $result, ?string $eventId = null): string
    {
        $result = $this->validate($result);
        $meta = $result['meta'];

        return DB::transaction(function () use ($result, $meta, $eventId): string {
            $key = ['school_id' => $meta['school_id'], 'form' => $meta['form'], 'period_from' => $meta['period']['from'], 'period_to' => $meta['period']['to']];
            $values = ['source_generation' => $meta['generation'], 'source_computed_at' => CarbonImmutable::parse($meta['computed_at'])->utc(),
                'result' => json_encode($result, JSON_THROW_ON_ERROR), 'event_id' => $eventId, 'updated_at' => now('UTC')];
            $inserted = GovSchoolFactInput::query()->insertOrIgnore($key + $values + ['created_at' => now('UTC')]);
            $query = $this->query($meta['school_id'], $meta['form'], $meta['period']['from'], $meta['period']['to']);
            $current = (clone $query)->lockForUpdate()->sole();
            if ($inserted !== 0) {
                return 'applied';
            }
            $order = $meta['generation'] <=> (int) $current->source_generation;
            if ($order === 0) {
                $order = CarbonImmutable::parse($meta['computed_at'])->utc() <=> CarbonImmutable::parse($current->source_computed_at)->utc();
            }
            if ($order < 0) {
                return 'stale';
            }
            if ($order === 0) {
                // jsonb key ordering and PHP empty-map encoding are not content changes.
                if (self::canonical($result) !== self::canonical(json_decode($current->result, true, flags: JSON_THROW_ON_ERROR))) {
                    throw new LogicException('Conflicting school facts at the same source version.');
                }

                return 'unchanged';
            }
            $query->update($values);

            return 'applied';
        });
    }

    public function read(string $schoolId, string $form, string $from, string $to): array
    {
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        $row = $this->query($schoolId, $form, $from, $to)->first();
        if ($row === null) {
            throw new CapabilityUnavailable('government.school.fact_inputs.'.$form, 'school', 'local_facts_missing');
        }

        return json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
    }

    private function query(string $schoolId, string $form, string $from, string $to): Builder
    {
        return GovSchoolFactInput::query()->where('gov_school_fact_inputs.school_id', $schoolId)
            ->where('form', $form)->where('period_from', $from)->where('period_to', $to);
    }

    private static function canonical(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (! is_array($value)) {
            return $value;
        }
        ksort($value);

        return array_map(self::canonical(...), $value);
    }
}
