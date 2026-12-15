<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Application\Observations\LearningHumanHandoff;
use AiCore\Contracts\Observations\HumanHandoffReceiverPort;
use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use AiCore\Infrastructure\Observations\DatabaseHumanHandoffRepository;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Pdo\Sqlite;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class HumanHandoffCasAndWithdrawTest extends TestCase
{
    private const SCOPE = 'school:8919ebd2-70d0-41a3-96d1-1b3915cc8661';

    private SQLiteConnection $db;

    private DatabaseHumanHandoffRepository $repository;

    private int $clock = 100;

    private array $objects = [];

    private array $drafts = [];

    protected function setUp(): void
    {
        $pdo = new Sqlite('sqlite::memory:');
        $pdo->createFunction('now', fn () => $this->clock);
        $pdo->createFunction('convert_to', fn ($value) => $value);
        $pdo->createFunction('convert_from', fn ($value) => $value);
        $pdo->createFunction('lo_from_bytea', function ($oid, $content) {
            $this->objects[] = $content;

            return array_key_last($this->objects);
        });
        $pdo->createFunction('lo_get', fn ($oid) => $this->objects[$oid]);
        $pdo->createFunction('lo_unlink', function ($oid) {
            unset($this->objects[$oid]);

            return 1;
        });
        $this->db = new class($pdo, ':memory:', '', ['name' => 'handoff']) extends SQLiteConnection
        {
            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                // Only adapt PG interval syntax. Exercise the real UPDATE predicate and RETURNING.
                return parent::selectOne(str_replace(" * interval '1 second'", '', $query), $bindings, $useReadPdo);
            }
        };
        $this->db->setTransactionManager(new DatabaseTransactionsManager);
        $migration = file_get_contents(dirname(__DIR__, 2).'/database/migrations/2026_12_14_000100_create_ai_human_handoffs_tables.php');
        $ddl = explode('CREATE OR REPLACE FUNCTION', explode("<<<'SQL'", $migration)[1])[0];
        $ddl = str_replace(['ai.ai_human_handoffs (tenant_scope', 'DEFAULT now()', 'INDEX IF NOT EXISTS uq_'],
            ['ai_human_handoffs (tenant_scope', 'DEFAULT (now())', 'INDEX IF NOT EXISTS ai.uq_'], $ddl);
        $pdo->exec("PRAGMA foreign_keys = ON; ATTACH ':memory:' AS ai; ".$ddl);
        $pdo->exec('CREATE TABLE ai_crisis_events (id TEXT); INSERT INTO ai_crisis_events VALUES (1)');
        $disk = $this->createStub(Filesystem::class);
        $disk->method('put')->willReturnCallback(function ($path, $contents) {
            $this->drafts[$path] = $contents;

            return true;
        });
        $disk->method('delete')->willReturnCallback(function ($path) {
            unset($this->drafts[$path]);

            return true;
        });
        $this->repository = new DatabaseHumanHandoffRepository($this->db, $disk, new Encrypter(random_bytes(32), 'AES-256-CBC'));
        $this->repository->prepare([
            'tenant_scope' => self::SCOPE, 'handoff_key' => 'h', 'student_id' => 'student',
            'session_id' => 'session', 'source_conversation_ref' => 'conversation', 'purpose' => 'lesson',
            'recipient_id' => 'teacher', 'summary' => ['goal' => 'learn'], 'source_revisions' => [],
            'confirmation_digest' => 'digest',
        ], 'student');
        $this->repository->transition(self::SCOPE, 'h', 'prepared', 'pending_dispatch', 'student');
        $this->repository->transition(self::SCOPE, 'h', 'pending_dispatch', 'receiver_persisted', 'receiver');
    }

    public function test_reclaim_fences_old_token_and_retains_only_a_draft(): void
    {
        $a = $this->repository->claim(self::SCOPE, 'h', 'A', 1, 10);
        $this->clock = 110;
        $this->assertLost(fn () => $this->repository->claim(self::SCOPE, 'h', 'B', 2, 10));
        $this->clock++;
        $this->assertLost(fn () => $this->repository->claim(self::SCOPE, 'h', 'B', 1, 10));
        $b = $this->repository->claim(self::SCOPE, 'h', 'B', 2, 10);
        self::assertSame(3, $b['assignment_version']);
        self::assertNotSame($a['claim_token'], $b['claim_token']);
        $this->assertLost(fn () => $this->repository->submitResponse(self::SCOPE, 'h', 'A', $a['claim_token'], 2, 'old'));
        self::assertCount(1, $this->drafts);
        self::assertNull($this->repository->find(self::SCOPE, 'h')['delivery_outbox_id']);
        $this->assertLost(fn () => $this->repository->submitResponse(self::SCOPE, 'h', 'B', $a['claim_token'], 3, 'wrong token'));
        $this->clock = 122;
        $outbox = $this->repository->submitResponse(self::SCOPE, 'h', 'B', $b['claim_token'], 3, 'valid after expiry');
        self::assertSame($outbox, $this->repository->find(self::SCOPE, 'h')['delivery_outbox_id']);
        self::assertSame(['prepared', 'pending_dispatch', 'receiver_persisted', 'claimed', 'claimed', 'response_submitted'],
            $this->db->table('ai.ai_human_handoff_events')->orderBy('rowid')->pluck('to_state')->all());
        $row = $this->repository->withdraw(self::SCOPE, 'h', 'student');
        self::assertSame('withdrawn_after_disclosure', $row['state']);
        self::assertNull($row['delivery_outbox_id']);
        self::assertCount(2, $this->drafts);
    }

    public function test_withdraw_before_view_revokes_preview_and_blocks_both_writers(): void
    {
        $claim = $this->repository->claim(self::SCOPE, 'h', 'A', 1, 10);
        $row = $this->repository->withdraw(self::SCOPE, 'h', 'student');
        self::assertSame('withdrawn', $row['state']);
        self::assertNull($row['summary']);
        self::assertSame([], $this->objects);
        $this->assertLost(fn () => $this->repository->claim(self::SCOPE, 'h', 'B', 2, 10));
        $this->assertLost(fn () => $this->repository->submitResponse(self::SCOPE, 'h', 'A', $claim['claim_token'], 2, 'late'));
        self::assertSame(1, $this->db->table('ai_crisis_events')->count());
    }

    public function test_after_acknowledgement_the_receiver_is_notified_and_crisis_is_untouched(): void
    {
        $this->repository->claim(self::SCOPE, 'h', 'A', 1, 10);
        $this->repository->transition(self::SCOPE, 'h', 'claimed', 'human_acknowledged', 'receiver');
        $receiver = $this->createMock(HumanHandoffReceiverPort::class);
        $receiver->expects(self::once())->method('withdrawHandoff')->with('h', 'withdrawn_after_disclosure:A')->willReturn([]);
        $service = new LearningHumanHandoff($this->createStub(ObservationDecisionAuthorityPort::class),
            $this->createStub(ObservationSourceCustodyPort::class), $receiver, $this->repository);
        $previous = DB::getFacadeRoot();
        DB::swap($this->db);
        try {
            $row = $service->withdrawDispatchedHandoff('h', 'consent', self::SCOPE, 'student');
        } finally {
            DB::swap($previous);
        }
        self::assertSame('withdrawn_after_disclosure', $row['state']);
        self::assertSame('digest', $row['confirmation_digest']);
        self::assertSame('A', $row['claimed_by_teacher_id']);
        self::assertSame([], $this->objects);
        self::assertSame(1, $this->db->table('ai_crisis_events')->count());
    }

    public function test_a_private_owner_can_reuse_a_school_key_without_crossing_scopes(): void
    {
        $scope = 'private:198787ab-39ce-48f5-8391-930b2965ce89';
        $private = $this->repository->find(self::SCOPE, 'h');
        $private['tenant_scope'] = $scope;
        $private['student_id'] = substr($scope, 8);
        $this->repository->prepare($private, 'student');
        $this->assertLost(fn () => $this->repository->claim($scope, 'h', 'A', 1, 10));
        $this->repository->withdraw($scope, 'h', 'student');
        self::assertSame('withdrawn', $this->repository->find($scope, 'h')['state']);
        self::assertSame(['goal' => 'learn'], $this->repository->find(self::SCOPE, 'h')['summary']);
        self::assertSame('receiver_persisted', $this->repository->find(self::SCOPE, 'h')['state']);
    }

    public function test_failed_audit_rolls_back_the_claim(): void
    {
        $this->db->statement("CREATE TRIGGER ai.reject BEFORE INSERT ON ai_human_handoff_events BEGIN SELECT RAISE(ABORT, 'audit failed'); END");
        try {
            $this->repository->claim(self::SCOPE, 'h', 'A', 1, 10);
            self::fail('Audit failure should abort the claim.');
        } catch (QueryException $error) {
            self::assertStringContainsString('audit failed', $error->getMessage());
        }
        self::assertSame('receiver_persisted', $this->repository->find(self::SCOPE, 'h')['state']);
    }

    private function assertLost(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Expected claim_lost.');
        } catch (ConflictHttpException $error) {
            self::assertSame(409, $error->getStatusCode());
            self::assertSame('claim_lost', $error->getMessage());
        }
    }
}
