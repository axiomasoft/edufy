<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Vetting;

use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\StoredOutcome;
use Edufy\Wire\Server\WireResponse;
use Government\Domain\Models\VettingApprovalIntent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class ReviewerPreparationMigrationTest extends ServiceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        CanonicalReferenceDouble::accept();
    }

    public function test_empty_rollback_reinstall_and_pending_used_custody_are_guarded(): void
    {
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_17_020000_create_vetting_approval_intents.php';
        $migration->down();
        $this->assertFalse(Schema::hasTable('gov_vetting_approval_intents'));
        $migration->up();
        $intent = VettingApprovalIntent::query()->create([
            'caller_service' => 'identity', 'operation_id' => CallContext::uuid(), 'actor_account_id' => CallContext::uuid(),
            'verification_id' => CallContext::uuid(), 'ministry_id' => CallContext::uuid(), 'basis_revision' => 0,
            'snapshot' => ['basis_revision' => 0], 'approval' => ['basis_verified' => true], 'file_version_ids' => [CallContext::uuid()],
            'input_hash' => hash('sha256', 'decision'), 'prepared_operation_id' => CallContext::uuid(),
            'prepare_input_hash' => hash('sha256', 'prepare'), 'state' => 'prepare_unknown',
            'created_at' => now()->subDays(31), 'retain_until' => now()->subDay(),
        ]);
        foreach (['prepare_unknown', 'prepared', 'approved'] as $state) {
            $intent->forceFill(['state' => $state, 'expires_at' => $intent->expires_at ?? now()->addMinutes(15)])->save();
            $this->refused(fn () => $migration->down());
            $this->refused(fn () => $intent->delete());
            $this->refused(fn () => DB::table($intent->getTable())->where('operation_id', $intent->operation_id)->update(['prepared_operation_id' => CallContext::uuid()]));
        }
        $this->refused(fn () => DB::table($intent->getTable())->where('operation_id', $intent->operation_id)->update(['expires_at' => now()->addDay()]));
        $this->assertTrue(Schema::hasTable('gov_vetting_commands'));
        $this->assertSame(1, VettingApprovalIntent::query()->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_government_registry_and_local_checkpoint_roll_back_together_and_terminal_outcome_is_immutable(): void
    {
        $registry = new PostgresIdempotencyRegistry(
            query: static fn ($sql, $bindings) => DB::select($sql, $bindings),
            inTransaction: static fn () => DB::transactionLevel() > 0,
            transaction: static fn ($operation) => DB::transaction($operation), table: 'gov_vetting_commands', owner: 'government');
        $s = CallContext::uuid();
        $body = ['operation_id' => $s, 'status' => 'done', 'revision' => 0, 'data' => (object) []];
        try {
            $registry->runCommand('identity', $s, function () use ($registry, $s, $body): never {
                $registry->remember('identity', $s, new StoredOutcome(hash('sha256', 'input'), 200, $body, 'actor:reviewer'), 30);
                throw new LogicException('Fault before local commit.');
            });
            $this->fail('Fault committed a result.');
        } catch (LogicException) {
            $this->assertNull($registry->find('identity', $s));
        }
        $registry->runCommand('identity', $s, function () use ($registry, $s, $body): WireResponse {
            $registry->remember('identity', $s, new StoredOutcome(hash('sha256', 'input'), 200, $body, 'actor:reviewer'), 30);

            return new WireResponse(200, $body);
        });
        $this->assertSame(200, $registry->find('identity', $s)->status);
        $this->refused(fn () => DB::table('gov_vetting_commands')->delete());
        $this->refused(fn () => DB::table('gov_vetting_commands')->update(['http_status' => 409]));
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_installed_owning_sql_objects_and_generated_catalog_match_the_migration(): void
    {
        $catalog = json_decode(file_get_contents(base_path('bootstrap/catalog/data-ownership.json')), true, flags: JSON_THROW_ON_ERROR);
        $ids = array_column($catalog['objects'], 'id');
        foreach (['table:gov_vetting_approval_intents', 'table:gov_vetting_commands', 'function:gov_vetting_intent_custody',
            'trigger:gov_vetting_approval_intents.gov_vetting_intent_custody', 'trigger:gov_vetting_commands.gov_vetting_command_custody',
            'trigger:gov_vetting_approval_intents.k1_canonical_reference_vetting_intent',
            'constraint:gov_vetting_intent_shape', 'constraint:gov_vetting_command_terminal'] as $id) {
            $this->assertContains($id, $ids);
            $object = $catalog['objects'][array_search($id, $ids, true)];
            $this->assertSame(['Government', 'government', 'government'], [$object['owner_module'], $object['owner_service'], $object['schema']]);
        }
        $tables = DB::select("SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = current_schema() AND c.relname IN ('gov_vetting_approval_intents','gov_vetting_commands') AND c.relkind = 'r'");
        $this->assertCount(2, $tables);
        $this->assertCount(1, DB::select("SELECT p.oid FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = current_schema() AND p.proname = 'gov_vetting_intent_custody' AND NOT p.prosecdef"));
        $this->assertCount(3, DB::select("SELECT t.oid FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema()
            AND t.tgname IN ('gov_vetting_intent_custody','gov_vetting_command_custody','k1_canonical_reference_vetting_intent')"));
        $this->assertCount(2, DB::select("SELECT c.oid FROM pg_constraint c JOIN pg_namespace n ON n.oid = c.connamespace
            WHERE n.nspname = current_schema() AND c.conname IN ('gov_vetting_intent_shape','gov_vetting_command_terminal')"));
        $migration = 'modules/government/Government/database/migrations/2026_10_17_020000_create_vetting_approval_intents.php';
        $registered = array_values(array_filter($catalog['migrations'], fn ($m) => $m['path'] === $migration));
        $this->assertCount(1, $registered);
        $this->assertSame(hash_file('sha256', dirname(base_path(), 2).'/'.$migration), $registered[0]['sha256']);
    }

    private function refused(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Custody was discarded.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('custody', $error->getMessage());
        }
    }
}
