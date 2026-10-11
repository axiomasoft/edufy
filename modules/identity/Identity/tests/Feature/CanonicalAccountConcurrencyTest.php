<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Application\Users\MergeDuplicateAccounts;
use Identity\Domain\Models\User;
use Identity\Tests\Support\CarrierAuditProbe;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class CanonicalAccountConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    /** @var list<Process> */
    private array $workers = [];

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::select('SELECT pg_advisory_unlock_all()');
        foreach ($this->workers as $worker) {
            $worker->stop();
        }
        parent::tearDown();
    }

    public function test_opposite_merges_cannot_form_a_cycle(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $actor = User::factory()->create(['is_platform_admin' => true]);
        DB::select("SELECT pg_advisory_lock(hashtextextended('identity-account-merge', 0))");
        $one = $this->worker('merge', $a, $b, $actor);
        $two = $this->worker('merge', $b, $a, $actor);
        $this->awaitBlocked(2);
        DB::select("SELECT pg_advisory_unlock(hashtextextended('identity-account-merge', 0))");
        $statuses = [$this->workerStatus($one), $this->workerStatus($two)];
        sort($statuses);
        $this->assertSame(['denied', 'ok'], $statuses);
        $this->assertTrue(($a->refresh()->merged_into_id === null) !== ($b->refresh()->merged_into_id === null));
        $this->assertSame(1, app(TenantContext::class)->runFor(TenantKey::platform(), fn () => CarrierAuditProbe::query()->where('action', 'identity.account.merged')->whereRaw('"carrier_audit"."school_id" is null')->count()));
    }

    public function test_sql_insert_waits_for_merge_commit_then_rejects_alias(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $actor = User::factory()->create(['is_platform_admin' => true]);
        DB::beginTransaction();
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(MergeDuplicateAccounts::class)->merge($actor->id, $a->id, $b->id, $a->id.':'.$b->id, 'confirmed'));
        $writer = $this->worker('insert', $a, $b, $actor);
        $this->awaitBlocked(1);
        DB::commit();
        $this->assertSame('denied', $this->workerStatus($writer));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $a->id)->count());
    }

    public function test_merge_waits_for_prior_user_reference_to_commit(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $actor = User::factory()->create(['is_platform_admin' => true]);
        DB::beginTransaction();
        DB::connection()->getPdo()->prepare('INSERT INTO sessions (id, user_id, payload, last_activity) VALUES (?, ?, ?, ?)')->execute(['before-merge', $a->id, '', 1]);
        $merger = $this->worker('merge', $a, $b, $actor);
        $this->awaitBlocked(1);
        $this->assertNull($a->refresh()->merged_into_id);
        DB::commit();
        $this->assertSame('ok', $this->workerStatus($merger));
        $this->assertSame($b->id, $a->refresh()->merged_into_id);
        $this->assertSame($a->id, DB::table('sessions')->where('id', 'before-merge')->value('user_id'));
    }

    private function worker(string $mode, User $source, User $target, User $actor): Process
    {
        $name = 'p59-'.bin2hex(random_bytes(8));
        $input = json_encode(['mode' => $mode, 'source' => $source->id, 'target' => $target->id, 'actor' => $actor->id, 'name' => $name], JSON_THROW_ON_ERROR);
        $worker = new Process([PHP_BINARY, __DIR__.'/Fixtures/canonical-account-worker.php', $input], base_path(), null, null, 30);
        $worker->start();
        $this->workers[] = $worker;

        return $worker;
    }

    private function awaitBlocked(int $count): void
    {
        $deadline = microtime(true) + 10;
        do {
            DB::select('SELECT pg_stat_clear_snapshot()');
            $rows = DB::select("SELECT pid FROM pg_stat_activity WHERE datname = current_database() AND application_name LIKE 'p59-%' AND wait_event_type = 'Lock'");
            if (count($rows) === $count) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->assertCount($count, $rows, implode("\n", array_map(fn (Process $p): string => $p->getErrorOutput().$p->getOutput(), $this->workers)));
    }

    private function workerStatus(Process $worker): string
    {
        $worker->wait();
        $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
        /** @var array{status:string} $result */
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result['status'];
    }
}
