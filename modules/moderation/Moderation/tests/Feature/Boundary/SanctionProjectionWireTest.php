<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Boundary;

use Edufy\Testing\CommittedDatabase;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Moderation\Application\Processes\SanctionProcess;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ModerationTestSupport;
use PDO;
use PDOException;
use Tests\TestCase;

final class SanctionProjectionWireTest extends TestCase
{
    use CommittedDatabase, ModerationTestSupport;

    private const BEARER = 'sanction-owner-export-bearer-secret-0001';

    private string $schoolA;

    private string $schoolB;

    private string $teacher;

    private string $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scriptOwners();
        $this->schoolA = $this->uuid();
        $this->schoolB = $this->uuid();
        $this->teacher = $this->uuid();
        $this->issuer = $this->uuid();
        $this->school->addStaff($this->schoolA, $this->teacher)->addReviewer($this->schoolA, $this->issuer);
        $this->school->platformModerators = [$this->issuer];
        $this->policy('school', $this->schoolA);
        $this->policy('platform', null);
        config()->set('moderation.wire.credentials', [
            ['caller' => 'school', 'sha256' => hash('sha256', self::BEARER), 'testing' => true,
                'operations' => ['moderation.sanctions.snapshot', 'moderation.sanctions.changes', 'moderation.sanctions.platform_snapshot', 'moderation.sanctions.platform_changes']],
            ['caller' => 'school', 'sha256' => hash('sha256', self::BEARER.'old'), 'testing' => true,
                'operations' => ['moderation.sanctions.check']],
            ['caller' => 'commerce', 'sha256' => hash('sha256', self::BEARER.'other'), 'testing' => true,
                'operations' => ['moderation.sanctions.snapshot', 'moderation.sanctions.changes']],
        ]);
        $this->app->forgetInstance(WireKernel::class);
    }

    public function test_migration_exports_every_overlapping_legacy_and_terminal_ground_without_synthetic_events(): void
    {
        $migration = $this->migration();
        $migration->down();
        try {
            $a = $this->ground();
            $b = $this->ground();
            $terminal = $this->ground(status: 'revoked');
            $expired = $this->ground(status: 'expired');
            $other = $this->ground($this->schoolB);
            $platform = $this->ground(platform: true);
            $this->ground(kind: 'warning');
        } finally {
            $migration->up();
        }
        $first = $this->snapshot(['page_size' => 1]);
        self::assertFalse($first['complete']);
        $records = $first['records'];
        $page = $first;
        while ($page['continuation'] !== null) {
            $page = $this->snapshot(['page_size' => 1, 'continuation' => $page['continuation']]);
            foreach (['snapshot_id', 'source_epoch', 'covered_scope', 'watermark', 'expires_at'] as $field) {
                self::assertSame($first[$field], $page[$field]);
            }
            $records = [...$records, ...$page['records']];
        }
        self::assertTrue($page['complete']);
        self::assertEqualsCanonicalizing([$a->id, $b->id, $terminal->id, $expired->id], array_column($records, 'sanction_id'));
        self::assertSame(['active', 'active', 'revoked', 'expired'], array_column($records, 'sanction_status'));
        foreach ($records as $record) {
            self::assertSame($this->teacher, $record['user_id']);
            self::assertSame($this->schoolA, $record['school_id']);
            self::assertSame('school', $record['scope']);
            self::assertSame(1, $record['sanction_revision']);
            self::assertFalse($record['deleted']);
        }
        self::assertSame([$other->id], array_column($this->snapshot(school: $this->schoolB)['records'], 'sanction_id'));
        self::assertSame([$platform->id], array_column($this->snapshot(platform: true)['records'], 'sanction_id'));
        self::assertSame([], $this->replay($first['replay_cursor'])['changes']);
        self::assertSame(0, DB::table('carrier_outbox')->count());
    }

    public function test_snapshot_pages_remain_fixed_while_inserts_transitions_and_deletions_replay_after_the_boundary(): void
    {
        $a = $this->ground();
        $b = $this->ground();
        $first = $this->snapshot(['page_size' => 1]);
        $this->inSchool($this->schoolA, fn () => app(SanctionProcess::class)->fire('sanctions.revoke', $b->id, [], $this->issuer));
        $this->inSchool($this->schoolA, fn () => $a->delete());
        $new = $this->ground();
        $last = $this->snapshot(['continuation' => $first['continuation']]);
        self::assertTrue($last['complete']);
        self::assertSame($first['snapshot_id'], $last['snapshot_id']);
        self::assertSame([$b->id], array_column($last['records'], 'sanction_id'));
        self::assertSame('active', $last['records'][0]['sanction_status']);
        self::assertSame(1, $last['records'][0]['sanction_revision']);
        $replay = $this->replay($first['replay_cursor']);
        self::assertTrue($replay['complete']);
        self::assertSame([$b->id, $a->id, $new->id], array_column(array_column($replay['changes'], 'record'), 'sanction_id'));
        self::assertSame([2, 2, 1], array_column(array_column($replay['changes'], 'record'), 'sanction_revision'));
        self::assertTrue($replay['changes'][1]['record']['deleted']);
        self::assertSame($replay['changes'], $this->replay($first['replay_cursor'])['changes']);
        $fresh = $this->snapshot();
        $deleted = array_values(array_filter($fresh['records'], fn (array $r): bool => $r['sanction_id'] === $a->id));
        self::assertTrue($deleted[0]['deleted']);
        self::assertSame(2, $deleted[0]['sanction_revision']);
    }

    public function test_replay_pages_fix_the_catch_up_point_and_the_returned_cursor_can_poll_later_commits(): void
    {
        $start = $this->snapshot();
        $a = $this->ground();
        $b = $this->ground();
        $first = $this->replay($start['replay_cursor'], 1);
        self::assertFalse($first['complete']);
        self::assertSame([$a->id], array_column(array_column($first['changes'], 'record'), 'sanction_id'));
        $later = $this->ground();
        $last = $this->replay($first['cursor'], 1);
        self::assertTrue($last['complete']);
        self::assertSame($first['watermark'], $last['watermark']);
        self::assertSame([$b->id], array_column(array_column($last['changes'], 'record'), 'sanction_id'));
        $poll = $this->replay($last['cursor']);
        self::assertSame([$later->id], array_column(array_column($poll['changes'], 'record'), 'sanction_id'));
        self::assertGreaterThan((int) $last['watermark'], (int) $poll['watermark']);
    }

    public function test_empty_scope_and_other_scope_positions_have_an_explicit_complete_fence(): void
    {
        $start = $this->snapshot();
        $platformStart = $this->snapshot(platform: true);
        self::assertTrue($start['complete']);
        self::assertSame([], $start['records']);
        self::assertNull($start['continuation']);
        $this->ground($this->schoolB);
        $platformGround = $this->ground(platform: true);
        $platformChanges = $this->wire('platform-changes', ['cursor' => $platformStart['replay_cursor']], platform: true)->assertOk()->json('data');
        self::assertTrue($platformChanges['complete']);
        self::assertSame([$platformGround->id], array_column(array_column($platformChanges['changes'], 'record'), 'sanction_id'));
        $changes = $this->replay($start['replay_cursor']);
        self::assertTrue($changes['complete']);
        self::assertSame([], $changes['changes']);
        self::assertGreaterThan((int) $start['watermark'], (int) $changes['watermark']);
        self::assertSame([], $this->replay($changes['cursor'])['changes']);
    }

    public function test_uncommitted_writer_cannot_be_overtaken_and_is_replayed_after_a_concurrent_snapshot(): void
    {
        $writer = $this->connection();
        $later = $this->connection();
        $id = $this->uuid();
        $writer->beginTransaction();
        try {
            $this->insert($writer, $id);
            $pendingPosition = (string) $writer->query('SELECT watermark FROM mod_sanction_source WHERE id = 1')->fetchColumn();
            $snapshot = $this->snapshot();
            self::assertSame([], $snapshot['records']);
            self::assertLessThan((int) $pendingPosition, (int) $snapshot['watermark']);
            $later->exec("SET lock_timeout = '100ms'");
            try {
                $this->insert($later, $this->uuid());
                self::fail('The later writer must wait for the source counter lock.');
            } catch (PDOException $error) {
                self::assertSame('55P03', $error->getCode());
            }
            self::assertSame([], $this->replay($snapshot['replay_cursor'])['changes']);
            $writer->commit();
        } finally {
            if ($writer->inTransaction()) {
                $writer->rollBack();
            }
        }
        $second = $this->uuid();
        $this->insert($later, $second);
        $changes = $this->replay($snapshot['replay_cursor']);
        self::assertSame([$id, $second], array_column(array_column($changes['changes'], 'record'), 'sanction_id'));
        self::assertSame($pendingPosition, $changes['changes'][0]['position']);
        self::assertSame((int) $pendingPosition + 1, (int) $changes['changes'][1]['position']);
    }

    public function test_rollback_reuses_the_uncommitted_counter_without_a_gap(): void
    {
        $before = $this->snapshot();
        $writer = $this->connection();
        $writer->beginTransaction();
        $this->insert($writer, $this->uuid());
        $writer->rollBack();
        $next = $this->ground();
        $changes = $this->replay($before['replay_cursor']);
        self::assertSame([$next->id], array_column(array_column($changes['changes'], 'record'), 'sanction_id'));
        self::assertSame((int) $before['watermark'] + 1, (int) $changes['watermark']);
    }

    public function test_named_event_and_ledger_writes_are_atomic_in_both_failure_directions(): void
    {
        $start = $this->snapshot();
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT p48_projection_outbox_failure CHECK (name <> 'moderation.sanction.issued' OR schema_version <> 2)");
        try {
            $this->expectWriteFailure(fn () => $this->issue());
        } finally {
            DB::statement('ALTER TABLE carrier_outbox DROP CONSTRAINT p48_projection_outbox_failure');
        }
        self::assertSame([], $this->replay($start['replay_cursor'])['changes']);
        self::assertSame($start['watermark'], $this->snapshot()['watermark']);
        self::assertSame(0, DB::table('carrier_outbox')->count());
        DB::statement('ALTER TABLE mod_sanction_changes ADD CONSTRAINT p48_projection_ledger_failure CHECK (sanction_revision < 1)');
        try {
            $this->expectWriteFailure(fn () => $this->issue());
        } finally {
            DB::statement('ALTER TABLE mod_sanction_changes DROP CONSTRAINT p48_projection_ledger_failure');
        }
        self::assertSame(0, DB::table('carrier_outbox')->count());
        self::assertSame([], $this->snapshot()['records']);
        $id = $this->issue();
        $issued = $this->snapshot();
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT p48_projection_revoke_failure CHECK (name <> 'moderation.sanction.revoked')");
        try {
            $this->expectWriteFailure(fn () => $this->inSchool($this->schoolA,
                fn () => app(SanctionProcess::class)->fire('sanctions.revoke', $id, [], $this->issuer)));
        } finally {
            DB::statement('ALTER TABLE carrier_outbox DROP CONSTRAINT p48_projection_revoke_failure');
        }
        self::assertSame([], $this->replay($issued['replay_cursor'])['changes']);
        self::assertSame(1, $this->snapshot()['records'][0]['sanction_revision']);
        $this->inSchool($this->schoolA, fn () => app(SanctionProcess::class)->fire('sanctions.revoke', $id, [], $this->issuer));
        $record = $this->replay($issued['replay_cursor'])['changes'][0]['record'];
        self::assertSame('revoked', $record['sanction_status']);
        self::assertSame(2, $record['sanction_revision']);
        self::assertSame(2, $this->outbox('moderation.sanction.revoked')[0]['sanction_revision']);
    }

    public function test_export_requires_new_grants_and_binds_tokens_to_scope_caller_and_mode(): void
    {
        $this->ground();
        $this->ground();
        $start = $this->snapshot(['page_size' => 1]);
        foreach (['', 'unknown'] as $bearer) {
            $this->wire('snapshot', [], bearer: $bearer)->assertUnauthorized();
            $this->wire('changes', ['cursor' => $start['replay_cursor']], bearer: $bearer)->assertUnauthorized();
        }
        foreach (['snapshot' => [], 'changes' => ['cursor' => $start['replay_cursor']], 'platform-snapshot' => [],
            'platform-changes' => ['cursor' => $start['replay_cursor']]] as $op => $payload) {
            $this->wire($op, $payload, bearer: self::BEARER.'old')->assertForbidden();
        }
        $this->wire('snapshot', [], platform: true)->assertForbidden();
        $this->wire('platform-snapshot', [])->assertForbidden();
        $this->wire('changes', ['cursor' => $start['replay_cursor']], school: $this->schoolB)->assertForbidden();
        $this->wire('changes', ['cursor' => $start['replay_cursor']], bearer: self::BEARER.'other')->assertForbidden();
        $this->wire('platform-changes', ['cursor' => $start['replay_cursor']], platform: true)->assertForbidden();
        $this->wire('snapshot', ['continuation' => $start['continuation']], school: $this->schoolB)->assertForbidden();
        $this->wire('snapshot', ['continuation' => $start['continuation']], bearer: self::BEARER.'other')->assertForbidden();
        $this->wire('changes', ['cursor' => $start['continuation']])->assertStatus(422);
        $this->wire('snapshot', ['continuation' => $start['replay_cursor']])->assertStatus(422);
        $this->wire('changes', ['cursor' => $start['replay_cursor'].'tamper'])->assertStatus(422);
        foreach ([0, 501] as $size) {
            $this->wire('snapshot', ['page_size' => $size])->assertStatus(422);
        }
    }

    public function test_expiry_and_source_reset_require_a_new_generation(): void
    {
        $this->ground();
        $this->ground();
        $start = $this->snapshot(['page_size' => 1]);
        $this->travel(25)->hours();
        try {
            $this->wire('snapshot', ['continuation' => $start['continuation']])->assertStatus(409);
            $this->wire('changes', ['cursor' => $start['replay_cursor']])->assertStatus(409);
        } finally {
            $this->travelBack();
        }
        DB::table('mod_sanction_source')->where('id', 1)->update(['epoch' => $this->uuid()]);
        $this->wire('changes', ['cursor' => $start['replay_cursor']])->assertStatus(409);
        self::assertNotSame($start['snapshot_id'], $this->snapshot()['snapshot_id']);
        DB::table('mod_sanction_snapshots')->where('id', $start['snapshot_id'])->delete();
        $this->wire('changes', ['cursor' => $start['replay_cursor']])->assertStatus(409);
    }

    public function test_metadata_erasure_does_not_advance_revision_and_identity_or_tombstone_reuse_is_rejected(): void
    {
        $ground = $this->ground();
        $start = $this->snapshot();
        $this->inSchool($this->schoolA, fn () => $ground->update(['reason' => '[erased]']));
        self::assertSame([], $this->replay($start['replay_cursor'])['changes']);
        foreach (['user_id' => $this->uuid(), 'kind' => 'warning', 'school_id' => $this->schoolB] as $field => $value) {
            // Use an independent SQL session to exercise the DB invariant underneath tenant/model guards.
            $writer = $this->connection();
            try {
                $query = $writer->prepare('UPDATE mod_sanctions SET '.$field.' = ? WHERE id = ?');
                $query->execute([$value, $ground->id]);
                self::fail('Exported identity must be immutable.');
            } catch (PDOException $error) {
                self::assertSame('P0001', $error->getCode());
            }
        }
        $this->inSchool($this->schoolA, fn () => $ground->delete());
        $this->expectWriteFailure(fn () => $this->inSchool($this->schoolA, fn () => Sanction::factory()->create([
            'id' => $ground->id, 'school_id' => $this->schoolA, 'user_id' => $this->teacher, 'kind' => 'teaching_suspension',
        ])));
        $this->expectWriteFailure(fn () => DB::statement('TRUNCATE mod_sanctions CASCADE'));
        self::assertTrue($this->snapshot()['records'][0]['deleted']);
    }

    private function ground(?string $school = null, bool $platform = false, string $status = 'active', string $kind = 'teaching_suspension'): Sanction
    {
        $school = $platform ? null : ($school ?? $this->schoolA);

        return $this->inScope($platform ? 'platform' : 'school', $school, fn () => Sanction::factory()->create([
            'school_id' => $school, 'user_id' => $this->teacher, 'kind' => $platform ? 'platform_ban' : $kind,
            'status' => $status, 'starts_at' => now()->addDay(), 'ends_at' => now()->subDay(),
        ]));
    }

    private function issue(): string
    {
        return $this->inSchool($this->schoolA, function (): string {
            $report = Report::factory()->create(['school_id' => $this->schoolA, 'reportable_id' => $this->teacher, 'resolution' => 'sanction']);

            return app(SanctionProcess::class)->issue([
                'report_id' => $report->id, 'school_id' => $this->schoolA, 'user_id' => $this->teacher,
                'kind' => 'teaching_suspension', 'reason' => 'projection test',
            ], $this->issuer);
        });
    }

    private function expectWriteFailure(callable $write): void
    {
        try {
            $write();
            self::fail('The database invariant must reject this write.');
        } catch (QueryException) {
            self::assertTrue(true);
        }
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 3).'/database/migrations/2026_10_28_000000_create_sanction_projection_ledger.php';
    }

    private function connection(): PDO
    {
        $config = DB::connection()->getConfig();
        self::assertSame('edufy_'.getenv('TEST_RUN_ID').'_test', $config['database']);
        $pdo = new PDO('pgsql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'],
            $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('SET search_path TO moderation, public');

        return $pdo;
    }

    private function insert(PDO $pdo, string $id): void
    {
        $insert = $pdo->prepare("INSERT INTO mod_sanctions (id, school_id, user_id, kind, issued_by, reason, status, starts_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'concurrent', 'active', now(), now(), now())");
        $insert->execute([$id, $this->schoolA, $this->teacher, 'teaching_suspension', $this->issuer]);
    }

    private function snapshot(array $payload = [], ?string $school = null, bool $platform = false): array
    {
        return $this->wire($platform ? 'platform-snapshot' : 'snapshot', $payload, $school, $platform)->assertOk()->json('data');
    }

    private function replay(string $cursor, int $size = 100): array
    {
        return $this->wire('changes', ['cursor' => $cursor, 'page_size' => $size])->assertOk()->json('data');
    }

    private function wire(string $operation, array $payload, ?string $school = null, bool $platform = false, string $bearer = self::BEARER): TestResponse
    {
        return $this->withToken($bearer)->postJson('/internal/v1/sanctions/'.$operation, [
            'operation_id' => $this->uuid(), 'correlation_id' => $this->uuid(), 'causation_id' => null, 'actor_credential' => null,
            'scope' => ['type' => $platform ? 'platform' : 'school', 'owner' => 'moderation',
                'id' => $platform ? null : ($school ?? $this->schoolA), 'purpose' => 'sanctions.export'],
            'reason' => null, 'payload' => (object) $payload,
        ]);
    }
}
