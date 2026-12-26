<?php

declare(strict_types=1);

namespace AiCore\Application\Cost;

use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/** Provider money stays local. The funding references carry identifiers only. */
final readonly class LeafCostLedgerService
{
    public function __construct(private Connection $db) {}

    /**
     * @param  array{provider:string,provider_leaf_id:string,source_channel:string,kind:string,cost_minor:?int,adjusts?:string,supersedes?:string}  $event
     * @return array{leaf_id:string,duplicate:bool}
     */
    public function record(string $tenant, string $run, string $attempt, ?string $currency, array $event): array
    {
        $kind = $event['kind'];
        $amount = $event['cost_minor'];
        $key = ['tenant_scope' => $tenant, 'provider' => $event['provider']];
        $identity = $key + ['provider_leaf_id' => $event['provider_leaf_id']];
        if ($tenant === '' || $run === '' || $attempt === '' || $event['provider'] === ''
            || $event['provider_leaf_id'] === '' || $event['source_channel'] === ''
            || ! in_array($kind, ['known', 'unknown_placeholder', 'adjustment_delta'], true)
            || ($kind === 'unknown_placeholder' ? $amount !== null : ! is_int($amount) || ! $currency)
            || ($kind === 'adjustment_delta') !== isset($event['adjusts'])
            || ($kind !== 'known' && isset($event['supersedes']))
            || ($event['adjusts'] ?? null) === $event['provider_leaf_id']) {
            throw new DomainException('Invalid provider cost fact.');
        }

        return $this->db->transaction(function () use ($key, $identity, $run, $attempt, $currency, $event, $kind, $amount): array {
            // Serialize even the missing-original case. A row lock alone cannot protect an absent row.
            if ($this->db->getDriverName() === 'pgsql') {
                $this->db->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [json_encode([$key, $run], JSON_THROW_ON_ERROR)]);
            }
            $leaves = $this->db->table('cllm_cost_leaf_events');
            $scope = (clone $leaves)->where($key + ['run_id' => $run]);
            $original = $kind === 'adjustment_delta'
                ? (clone $scope)->where('kind', 'known')->where('provider_leaf_id', $event['adjusts'])->first()
                : null;
            if ($original !== null && $original->currency !== $currency) {
                throw new DomainException('Adjustment currency mismatch.');
            }
            $pending = $kind === 'adjustment_delta' && $original === null;
            $values = [
                'run_id' => $run, 'kind' => $kind, 'cost_minor' => $amount, 'currency' => $currency,
                'adjusts_leaf_id' => $original?->leaf_id,
                'pending_adjusts_provider_leaf_id' => $pending ? $event['adjusts'] : null,
            ];
            $stored = (clone $leaves)->where($identity)->first();
            $id = $stored?->leaf_id ?? (string) Str::uuid7();
            if ($stored === null) {
                $leaves->insert($identity + $values + ['leaf_id' => $id, 'attempt_id' => $attempt,
                    'source_channel' => $event['source_channel'], 'orphan_pending' => $pending]);
            } else {
                foreach ($values as $field => $value) {
                    if ($value !== $stored->$field) {
                        throw new DomainException('Conflicting provider leaf.');
                    }
                }
            }

            if (isset($event['supersedes'])) {
                $target = (clone $scope)->where('provider_leaf_id', $event['supersedes'])->where('kind', 'unknown_placeholder');
                $placeholder = (clone $target)->firstOrFail();
                if ($placeholder->superseded_by_id !== null && $placeholder->superseded_by_id !== $id) {
                    throw new DomainException('Placeholder already resolved.');
                }
                $target->update(['superseded_by_id' => $id]);
            }
            if ($kind === 'known') {
                $scope->where('orphan_pending', true)->where('pending_adjusts_provider_leaf_id', $event['provider_leaf_id'])
                    ->where('currency', $currency)->update(['adjusts_leaf_id' => $id, 'orphan_pending' => false,
                        'pending_adjusts_provider_leaf_id' => null]);
            }

            return ['leaf_id' => $id, 'duplicate' => $stored !== null];
        });
    }

    /** @return array{complete:bool,total_minor:int,has_unknown:bool,orphan_pending:bool} */
    public function aggregate(string $tenant, string $run): array
    {
        $unknown = $pending = false;
        $sum = 0;
        $currency = null;
        $rows = $this->db->table('cllm_cost_leaf_events')->where(['tenant_scope' => $tenant, 'run_id' => $run])
            ->whereNull('superseded_by_id')->get();
        foreach ($rows as $leaf) {
            if ($leaf->orphan_pending) {
                $pending = true;
            } elseif ($leaf->kind === 'unknown_placeholder') {
                $unknown = true;
            } else {
                $currency ??= $leaf->currency;
                $sum += $leaf->cost_minor;
                if ($currency !== $leaf->currency || ! is_int($sum)) {
                    throw new DomainException('Incompatible or overflowing provider costs.');
                }
            }
        }

        return ['complete' => $rows->isNotEmpty() && ! $unknown && ! $pending, 'total_minor' => $sum,
            'has_unknown' => $unknown, 'orphan_pending' => $pending];
    }

    public function allocateFunding(string $leafId, string $kind, string $ref): void
    {
        if (! in_array($kind, ['capture', 'usage_fact'], true) || $ref === '') {
            throw new DomainException('Invalid funding reference.');
        }
        $this->db->transaction(function () use ($leafId, $kind, $ref): void {
            $this->db->table('cllm_cost_leaf_events')->where('leaf_id', $leafId)->where('kind', '<>', 'unknown_placeholder')
                ->where('orphan_pending', false)->whereNull('superseded_by_id')->lockForUpdate()->firstOrFail();
            $allocations = $this->db->table('cllm_funding_allocations');
            $row = ['leaf_id' => $leafId, 'funding_kind' => $kind, 'funding_ref' => $ref];
            if ($allocations->insertOrIgnore($row) === 0 && ! $allocations->where($row)->exists()) {
                throw new DomainException('Leaf already funded.');
            }
        });
    }

    /** Round once, at freeze, after summing credits for the whole window. */
    public static function freezeOverage(string $creditsMinor, string $pricePerBlockMinor, string $blockSizeMinor): string
    {
        if (! ctype_digit($creditsMinor) || ! ctype_digit($pricePerBlockMinor)
            || ! ctype_digit($blockSizeMinor) || bccomp($blockSizeMinor, '0', 0) <= 0) {
            throw new DomainException('Invalid overage window.');
        }
        $numerator = bcmul($creditsMinor, $pricePerBlockMinor, 0);

        return bcdiv(bcadd($numerator, bcdiv($blockSizeMinor, '2', 0), 0), $blockSizeMinor, 0);
    }
}
