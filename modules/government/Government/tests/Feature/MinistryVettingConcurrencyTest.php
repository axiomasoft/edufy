<?php

declare(strict_types=1);

namespace Government\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Application\Ports\School\PrescreenPort;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Platform\Domain\Models\AuditLog;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class MinistryVettingConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        // This isolated test deliberately creates history incompatible with the
        // old schema. Remove its fixtures before DatabaseMigrations rolls back.
        if ($this->app !== null && Schema::hasTable('idt_ministry_staff')) {
            DB::table('idt_ministry_staff')->delete();
        }
        parent::tearDown();
    }

    public function test_two_connections_serialize_approval_and_renewal_without_duplicate_effects(): void
    {
        $user = User::factory()->create();
        $reviewer = User::factory()->create(['is_platform_admin' => true]);
        $ministry = Ministry::factory()->create();
        $this->app->instance(PrescreenPort::class, new class implements PrescreenPort
        {
            public function start(array $verification): array
            {
                return ['verdict' => 'allow'];
            }
        });
        for ($round = 1; $round <= 2; $round++) {
            $id = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($user, $ministry): string {
                $p = app(MinistryVettingProcess::class);
                $id = $p->submit(payload: ['user_id' => $user->id, 'ministry_id' => $ministry->id,
                    'basis_kind' => 'order', 'basis_reference' => 'Concurrent order', 'requested_until' => today()->addMonthsNoOverflow(18)->toDateString()], actorId: $user->id);
                $p->startPrescreen(verificationId: $id);

                return $id;
            });
            // Connection 1 holds the real row lock and makes the durable transition.
            DB::beginTransaction();
            app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(MinistryVettingProcess::class)->fire(
                edge: 'gov_vetting.approve', verificationId: $id, payload: ['basis_verified' => true, 'basis_verified_offline' => true], actorId: $reviewer->id));
            $script = <<<'WORKER'
require 'tests/Support/TestResourceGuard.php';
\Tests\Support\TestResourceGuard::configure();
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
\Tests\Support\TestResourceGuard::assertSafe($app);
\Illuminate\Support\Facades\DB::select("SELECT set_config('application_name', 'edufy-p56-approval-worker', false)");
$result = app(\Edufy\Kernel\Tenancy\TenantContext::class)->runPlatform(fn () => app(\Government\Contracts\MinistryVettingProcess::class)->fire(
    edge: 'gov_vetting.approve', verificationId: $argv[1], payload: ['basis_verified' => true, 'basis_verified_offline' => true], actorId: $argv[2]));
echo $result;
WORKER;
            $worker = new Process([PHP_BINARY, '-r', $script, $id, $reviewer->id], base_path(), timeout: 20);
            $worker->start();
            try {
                $deadline = microtime(true) + 10;
                $blocked = false;
                do {
                    DB::select('SELECT pg_stat_clear_snapshot()');
                    $blocked = (bool) DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname = current_database() AND application_name = 'edufy-p56-approval-worker' AND wait_event_type = 'Lock') AS waiting")->waiting;
                    if ($blocked || ! $worker->isRunning()) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                self::assertTrue($blocked, $worker->getErrorOutput().$worker->getOutput());
                DB::commit();
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
                self::assertSame('approved', $worker->getOutput());
            } finally {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            self::assertSame($round, MinistryStaff::query()->count());
            self::assertSame(1, MinistryStaff::query()->where('is_active', true)->count());
            app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($round): void {
                self::assertSame($round, AuditLog::query()->where('action', 'gov_staff.appointed')->count());
                self::assertSame($round - 1, AuditLog::query()->where('action', 'gov_staff.revoked')->count());
            });
        }
    }
}
