<?php

declare(strict_types=1);

use Billing\Application\Reservations\ReservationRejected;
use Billing\Application\Reservations\ReserveCredits;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Reservation;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C4.1 U2: real concurrent reserves (forked processes, own DB connections, committed rows): the locked credit account
 * never lets live reservations exceed the balance, and parallel retries of one caller operation create one row.
 */
beforeEach(function (): void {
    expect(function_exists('pcntl_fork'))->toBeTrue('pcntl is required for the concurrency proof');
    $this->artisan('migrate:fresh')->assertSuccessful();
});

/** @param list<callable(): string> $jobs @return list<string> outcomes */
function forkReserves(array $jobs): array
{
    $dir = sys_get_temp_dir().'/bil-res-'.bin2hex(random_bytes(4));
    mkdir($dir);
    DB::disconnect();
    $pids = [];
    foreach ($jobs as $i => $job) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            DB::purge();
            try {
                $out = $job();
            } catch (ReservationRejected $e) {
                $out = 'rejected:'.$e->reason;
            } catch (Throwable $e) {
                $out = 'error:'.$e::class.':'.$e->getMessage();
            }
            file_put_contents("{$dir}/{$i}", $out);
            posix_kill(getmypid(), SIGKILL);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    DB::purge();
    $outcomes = [];
    foreach (array_keys($jobs) as $i) {
        $outcomes[] = (string) @file_get_contents("{$dir}/{$i}");
        @unlink("{$dir}/{$i}");
    }
    @rmdir($dir);

    return $outcomes;
}

function reserveJob(string $account, string $operationId, int $minor): callable
{
    return fn (): string => app(TenantContext::class)->runFor(TenantKey::platform(), fn (): string => app(ReserveCredits::class)
        ->reserve('ai', $operationId, str_repeat('c', 64), $account, $minor, 'ai.run', 300)['reservation']->id);
}

it('never over-reserves a credit account under parallel reserves', function (): void {
    $account = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): CreditAccount => CreditAccount::factory()->create(['balance' => '10.0000']));
    $outcomes = forkReserves(array_map(fn (): callable => reserveJob($account->id, (string) Str::uuid7(), 30000), range(1, 6)));

    $ok = array_filter($outcomes, fn (string $o): bool => Str::isUuid($o));
    expect(array_filter($outcomes, fn (string $o): bool => str_starts_with($o, 'error:')))->toBe([])
        ->and(count($ok))->toBe(3)
        ->and((int) Reservation::query()->where('account_ref', $account->id)->sum('amount_minor'))->toBe(90000);
});

it('creates one reservation for parallel retries of one caller operation', function (): void {
    $account = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): CreditAccount => CreditAccount::factory()->create(['balance' => '10.0000']));
    $op = (string) Str::uuid7();
    $outcomes = forkReserves(array_map(fn (): callable => reserveJob($account->id, $op, 10000), range(1, 5)));

    expect(array_unique($outcomes))->toHaveCount(1)
        ->and(Str::isUuid($outcomes[0]))->toBeTrue($outcomes[0])
        ->and(Reservation::query()->where('operation_id', $op)->count())->toBe(1);
});
