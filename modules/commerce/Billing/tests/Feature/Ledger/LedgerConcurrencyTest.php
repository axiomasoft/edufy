<?php

declare(strict_types=1);

namespace Billing\Tests\Feature\Ledger;

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Symfony\Component\Process\Process;
use Tests\Support\TestResourceGuard;
use Tests\TestCase;

require_once __DIR__.'/support.php';

final class LedgerConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SetScopeLevelsSeeder::class);
        $this->seed(SetDefinitionsSeeder::class);
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();

        parent::tearDown();
    }

    public function test_billing_ledger_serializes_twenty_parallel_consumes_into_a_continuous_chain_on_real_postgresql(): void
    {
        $account = ledgerAccount(balance: '0.0000');
        ledgerGrant(account: $account, amount: '100.0000');

        $barrier = storage_path('framework/testing/ledger-'.Str::uuid());
        mkdir($barrier, recursive: true);
        $configPath = $barrier.'/config.json';
        file_put_contents($configPath, json_encode([
            'account_id' => $account->id,
            'barrier' => $barrier,
            'amount' => '1.0000',
        ], JSON_THROW_ON_ERROR));

        $worker = base_path('modules/commerce/Billing/tests/Feature/Ledger/Fixtures/ledger-consume-worker.php');
        $env = [
            'TEST_RUN_ID' => TestResourceGuard::runId(),
            'APP_ENV' => 'testing',
            'DB_DATABASE' => TestResourceGuard::databaseName(),
            'LARAVEL_STORAGE_PATH' => TestResourceGuard::storageRoot(),
            'FILESYSTEM_DISK' => 'testing',
        ];
        $processes = [];
        for ($slot = 1; $slot <= 20; $slot++) {
            $process = new Process([PHP_BINARY, $worker, $configPath, (string) $slot], base_path(), $env, null, 120);
            $process->start();
            $processes[] = $process;
        }

        $deadline = microtime(true) + 30;
        for ($slot = 1; $slot <= 20; $slot++) {
            $process = $processes[$slot - 1];
            while (! is_file($barrier.'/ready-'.$slot)) {
                if (! $process->isRunning() || microtime(true) > $deadline) {
                    self::fail('Ledger worker '.$slot.' did not reach the barrier: '.$process->getErrorOutput().$process->getOutput());
                }
                usleep(20_000);
            }
        }
        file_put_contents($barrier.'/release', '1');

        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        $okCount = collect($results)->where('result', 'ok')->count();
        self::assertSame(20, $okCount, json_encode($results, JSON_THROW_ON_ERROR));

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            $entries = CreditEntry::query()->where('account_id', $account->id)->orderBy('seq')->get();
            self::assertCount(21, $entries);

            $consumeEntries = $entries->where('entry_type', 'consume')->values();
            self::assertCount(20, $consumeEntries);

            $genesis = $entries->first();
            self::assertNull($genesis?->prev_entry_id);

            foreach ($entries->slice(1) as $index => $entry) {
                $previous = $entries[$index - 1];
                self::assertSame($previous->id, $entry->prev_entry_id);
                self::assertSame((string) $entry->delta, bcsub((string) $entry->balance_after, (string) $previous->balance_after, 4));
            }

            $accountFresh = CreditAccount::query()->findOrFail($account->id);
            self::assertSame((string) $entries->last()->balance_after, (string) $accountFresh->balance);
            self::assertSame('80.0000', (string) $accountFresh->balance);
        });

        foreach (glob($barrier.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($barrier);
    }
}
