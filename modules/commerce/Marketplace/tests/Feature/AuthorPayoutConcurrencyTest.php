<?php

declare(strict_types=1);

namespace Marketplace\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Marketplace\Domain\Market\Services\DecimalString;
use Platform\Domain\Models\AuditLog;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class AuthorPayoutConcurrencyTest extends TestCase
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

    public function test_concurrent_duplicate_returns_one_payout_outcome(): void
    {
        [$actor, $author, $profile] = $this->actors();
        $this->sale($profile, '100.00');
        $this->hold($profile);
        $one = $this->worker('payout', $profile, ['actor' => $actor->id, 'author' => $author->id, 'reference' => 'race-X', 'amount' => '30.00']);
        $two = $this->worker('payout', $profile, ['actor' => $actor->id, 'author' => $author->id, 'reference' => 'race-X', 'amount' => '30.00']);
        $this->awaitBlocked(2);
        $this->release($profile);

        $first = $this->workerResult($one);
        $second = $this->workerResult($two);
        $this->assertSame('ok', $first['status']);
        $this->assertSame('ok', $second['status']);
        $this->assertSame($first['entry_id'], $second['entry_id']);
        $this->assertSame(1, MktAuthorLedgerEntry::query()->where('entry_type', MktLedgerEntryType::Payout->value)->count());
        $this->assertSame('70.00', MktAuthorLedgerEntry::query()->findOrFail($first['entry_id'])->balance_after);
        $audits = app(TenantContext::class)->runFor(TenantKey::platform(),
            fn (): int => AuditLog::query()->where('action', 'marketplace.author_payout.recorded')->count(),
        );
        $this->assertSame(1, $audits);
    }

    public function test_different_authors_do_not_share_the_serialization_lock(): void
    {
        [$actor, $authorA, $profileA] = $this->actors();
        $authorB = User::factory()->create();
        $profileB = MktAuthorProfile::factory()->create(['user_id' => $authorB->id]);
        $this->sale($profileA, '100.00');
        $this->sale($profileB, '100.00');
        $this->hold($profileA);
        $blocked = $this->worker('payout', $profileA, ['actor' => $actor->id, 'author' => $authorA->id, 'reference' => 'author-A', 'amount' => '10.00']);
        $this->awaitBlocked(1);
        $independent = $this->worker('payout', $profileB, ['actor' => $actor->id, 'author' => $authorB->id, 'reference' => 'author-B', 'amount' => '20.00']);

        $resultB = $this->workerResult($independent);
        $this->assertSame('ok', $resultB['status']);
        $this->assertTrue($blocked->isRunning());
        $this->assertSame('80.00', MktAuthorLedgerEntry::query()->findOrFail($resultB['entry_id'])->balance_after);
        $this->release($profileA);
        $this->assertSame('ok', $this->workerResult($blocked)['status']);
    }

    public function test_payout_sale_and_refund_share_one_author_currency_chain(): void
    {
        [$actor, $author, $profile] = $this->actors();
        $refundedPurchase = $this->sale($profile, '100.00');
        $newPurchase = $this->purchase($profile, '50.00');
        $this->hold($profile);
        $workers = [
            $this->worker('payout', $profile, ['actor' => $actor->id, 'author' => $author->id, 'reference' => 'mixed-X', 'amount' => '30.00']),
            $this->worker('sale', $profile, ['purchase' => $newPurchase->id]),
            $this->worker('refund', $profile, ['purchase' => $refundedPurchase->id]),
        ];
        $this->awaitBlocked(3);
        $this->release($profile);
        foreach ($workers as $worker) {
            $result = $this->workerResult($worker);
            $this->assertSame('ok', $result['status'], json_encode($result, JSON_THROW_ON_ERROR));
        }

        $rows = MktAuthorLedgerEntry::query()->where('author_profile_id', $profile->id)->get()->keyBy('id');
        $this->assertCount(4, $rows);
        $nextByPrevious = $rows->keyBy(fn (MktAuthorLedgerEntry $entry): string => $entry->prev_entry_id ?? 'root');
        $previous = null;
        $balance = '0.00';
        for ($position = 0; $position < 4; $position++) {
            $entry = $nextByPrevious->get($previous ?? 'root');
            $this->assertInstanceOf(MktAuthorLedgerEntry::class, $entry);
            $balance = bcadd(DecimalString::of($balance), DecimalString::of($entry->delta), 2);
            $this->assertSame($balance, $entry->balance_after);
            $previous = $entry->id;
        }
        $this->assertSame('20.00', $balance);
        $this->assertSame(1, $rows->where('entry_type', MktLedgerEntryType::Payout)->count());
        $this->assertSame(1, $rows->where('entry_type', MktLedgerEntryType::RefundReversal)->count());
        $this->assertSame(2, $rows->where('entry_type', MktLedgerEntryType::SaleIncome)->count());
    }

    /** @return array{User, User, MktAuthorProfile} */
    private function actors(): array
    {
        $actor = User::factory()->create(['is_platform_admin' => true]);
        $author = User::factory()->create();
        $profile = MktAuthorProfile::factory()->create(['user_id' => $author->id]);

        return [$actor, $author, $profile];
    }

    private function purchase(MktAuthorProfile $profile, string $amount): MktPurchase
    {
        $listing = MktListing::factory()->create(['author_profile_id' => $profile->id]);

        return MktPurchase::factory()->create([
            'listing_id' => $listing->id,
            'amount' => $amount,
            'commission_rate' => '0.0000',
            'commission_amount' => '0.00',
            'author_amount' => $amount,
            'status' => MktPurchaseStatus::Paid->value,
            'paid_at' => now(),
        ]);
    }

    private function sale(MktAuthorProfile $profile, string $amount): MktPurchase
    {
        $purchase = $this->purchase($profile, $amount);
        DB::transaction(fn () => app(AuthorLedger::class)->recordSaleIncome($purchase, $profile->id));

        return $purchase;
    }

    /** @param array<string, string> $payload */
    private function worker(string $mode, MktAuthorProfile $profile, array $payload): Process
    {
        $input = json_encode([
            'mode' => $mode,
            'profile' => $profile->id,
            'name' => 'p510-'.bin2hex(random_bytes(8)),
            ...$payload,
        ], JSON_THROW_ON_ERROR);
        $worker = new Process([PHP_BINARY, base_path('modules/commerce/Marketplace/tests/Feature/Fixtures/author-payout-worker.php'), $input], base_path(), timeout: 60);
        $worker->start();
        $this->workers[] = $worker;

        return $worker;
    }

    private function hold(MktAuthorProfile $profile): void
    {
        DB::select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$this->lockKey($profile)]);
    }

    private function release(MktAuthorProfile $profile): void
    {
        DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$this->lockKey($profile)]);
    }

    private function lockKey(MktAuthorProfile $profile): string
    {
        return 'marketplace-author-ledger:'.$profile->id.':RUB';
    }

    private function awaitBlocked(int $count): void
    {
        $rows = [];
        $deadline = microtime(true) + 10;
        do {
            DB::select('SELECT pg_stat_clear_snapshot()');
            $rows = DB::select("SELECT pid FROM pg_stat_activity WHERE datname = current_database() AND application_name LIKE 'p510-%' AND wait_event_type = 'Lock'");
            if (count($rows) === $count) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        $this->assertCount($count, $rows, implode("\n", array_map(
            fn (Process $process): string => $process->getErrorOutput().$process->getOutput(),
            $this->workers,
        )));
    }

    /** @return array{status:string,entry_id:string} */
    private function workerResult(Process $worker): array
    {
        $worker->wait();
        $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
        /** @var array{status:string,entry_id:string} $result */
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result;
    }
}
