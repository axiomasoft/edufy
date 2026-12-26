<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Application\Cost\LeafCostLedgerService;
use DomainException;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class LeafCostLedgerVectorsTest extends TestCase
{
    private LeafCostLedgerService $ledger;

    private SQLiteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $this->db->statement('PRAGMA foreign_keys = ON');
        $this->db->unprepared(<<<'SQL'
            CREATE TABLE cllm_cost_leaf_events (
                leaf_id TEXT PRIMARY KEY, tenant_scope TEXT, provider TEXT, provider_leaf_id TEXT, source_channel TEXT,
                run_id TEXT, attempt_id TEXT, kind TEXT, adjusts_leaf_id TEXT REFERENCES cllm_cost_leaf_events(leaf_id),
                superseded_by_id TEXT REFERENCES cllm_cost_leaf_events(leaf_id), orphan_pending BOOLEAN, currency TEXT,
                cost_minor INTEGER, pending_adjusts_provider_leaf_id TEXT, UNIQUE(tenant_scope, provider, provider_leaf_id)
            );
            CREATE TABLE cllm_funding_allocations (
                leaf_id TEXT PRIMARY KEY REFERENCES cllm_cost_leaf_events(leaf_id), funding_kind TEXT, funding_ref TEXT
            );
        SQL);
        $this->ledger = new LeafCostLedgerService($this->db);
    }

    private function record(string $id, string $kind, ?int $cost, string $source, array $links = [], string $provider = 'loqum'): array
    {
        return $this->ledger->record('school:a', 'run', 'attempt', 'USD', $links + [
            'provider' => $provider, 'provider_leaf_id' => $id, 'source_channel' => $source, 'kind' => $kind, 'cost_minor' => $cost,
        ]);
    }

    public function test_billium_leaf_cost_ledger_aggregation(): void
    {
        $this->record('txt_1', 'known', 7, 'http_response', provider: 'openai');
        $this->record('voc_1_unk', 'unknown_placeholder', null, 'timeout_placeholder');
        self::assertSame(['complete' => false, 'total_minor' => 7, 'has_unknown' => true, 'orphan_pending' => false],
            $this->ledger->aggregate('school:a', 'run'));

        $relay = $this->record('voc_1', 'known', 3, 'loqum_relay', ['supersedes' => 'voc_1_unk']);
        $webhook = $this->record('voc_1', 'known', 3, 'provider_webhook');
        self::assertFalse($relay['duplicate']);
        self::assertSame(['leaf_id' => $relay['leaf_id'], 'duplicate' => true], $webhook);
        self::assertSame($relay['leaf_id'], $this->db->table('cllm_cost_leaf_events')->where('provider_leaf_id', 'voc_1_unk')->value('superseded_by_id'));
        $this->record('voc_1_adj', 'adjustment_delta', -1, 'loqum_relay', ['adjusts' => 'voc_1']);
        self::assertSame(['complete' => true, 'total_minor' => 9, 'has_unknown' => false, 'orphan_pending' => false],
            $this->ledger->aggregate('school:a', 'run'));
    }

    public function test_orphan_is_held_until_its_own_original_arrives(): void
    {
        $this->record('voc_2_adj', 'adjustment_delta', -1, 'loqum_relay', ['adjusts' => 'voc_2']);
        $this->ledger->record('school:b', 'run', 'attempt', 'USD', ['provider' => 'loqum',
            'provider_leaf_id' => 'voc_2', 'source_channel' => 'loqum_relay', 'kind' => 'known', 'cost_minor' => 3]);
        self::assertSame(['complete' => false, 'total_minor' => 0, 'has_unknown' => false, 'orphan_pending' => true],
            $this->ledger->aggregate('school:a', 'run'));
        $this->record('voc_2', 'known', 3, 'loqum_relay');
        self::assertSame(['complete' => true, 'total_minor' => 2, 'has_unknown' => false, 'orphan_pending' => false],
            $this->ledger->aggregate('school:a', 'run'));
    }

    public function test_one_leaf_cannot_fund_both_capture_and_usage_fact(): void
    {
        $leaf = $this->record('voc_1', 'known', 3, 'loqum_relay')['leaf_id'];
        $this->ledger->allocateFunding($leaf, 'capture', 'run');
        $this->ledger->allocateFunding($leaf, 'capture', 'run');
        self::assertSame(1, $this->db->table('cllm_funding_allocations')->count());
        $this->expectException(DomainException::class);
        $this->ledger->allocateFunding($leaf, 'usage_fact', 'overage');
    }

    public function test_freeze_rounds_the_full_credit_window_once(): void
    {
        self::assertSame('123', LeafCostLedgerService::freezeOverage('12345', '1000000', '100000000'));
        self::assertSame('100', LeafCostLedgerService::freezeOverage('10000', '1000000', '100000000'));
        self::assertSame('124', LeafCostLedgerService::freezeOverage('12350', '1000000', '100000000'));
    }
}
