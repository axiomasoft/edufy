<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Application\Reservations\SettleReservation;
use Billing\Infrastructure\Tariffler\Cutover\CutoverJournal;
use Billing\Infrastructure\Tariffler\Cutover\LegacyCreditBalanceMigrator;
use Billing\Infrastructure\Tariffler\Cutover\OperationOwnerRouter;
use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use DateTimeImmutable;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;

require_once __DIR__.'/TarifflerCatalogAndAuthorityTest.php';

final class LegacyCreditCutoverAndRollbackTest extends ServiceTestCase
{
    public static function owners(): array
    {
        return [['org_schools', 'school'], ['family', 'parent'], ['tutor', 'tutor'], ['ministry', 'ministry']];
    }

    #[DataProvider('owners')]
    public function test_migration_replay_and_cutback_for_each_canonical_holder(string $type, string $alias): void
    {
        [$id, $holder, $pool] = $this->account($type, $alias);
        $this->platform(function () use ($id, $holder, $pool) {
            $migrator = app(LegacyCreditBalanceMigrator::class);
            $ref = $holder->type.':'.$holder->externalId;
            self::assertSame('legacy', config('tariffler.cutover.default_mode'));
            $consents = DB::table('trf_consents')->count();
            $grant = $migrator->migrate($ref);
            self::assertSame($grant, $migrator->migrate($id));
            $row = DB::table('trf_grants')->where('id', $grant)->sole();
            self::assertSame('1234500', $row->initial_minor);
            self::assertSame(100, $row->priority);
            self::assertNull($row->expires_at);
            self::assertSame($consents, DB::table('trf_consents')->count());
            self::assertSame('0.0000', $this->balance($id));
            self::assertSame('tariffler', app(OperationOwnerRouter::class)->forReserve($ref));
            $receipt = $migrator->rollback($ref);
            self::assertSame($receipt, $migrator->rollback($id));
            self::assertSame($receipt, CutoverJournal::entry($id)->rollback_receipt_id);
            self::assertSame('123.4500', $this->balance($id));
            self::assertSame('0', $this->available($pool));
            self::assertSame(2, DB::table('bil_credit_entries')->where('account_id', $id)->count());
        });
    }

    public static function holds(): array
    {
        return [['reserved'], ['expired']];
    }

    #[DataProvider('holds')]
    public function test_unresolved_legacy_hold_blocks_migration_and_keeps_its_original_owner(string $state): void
    {
        [$id] = $this->account('family', 'parent');
        $this->platform(function () use ($id, $state) {
            $reservation = (string) Str::uuid7();
            $key = (string) Str::uuid7();
            $hash = hash('sha256', $key);
            DB::table('bil_reservations')->insert(['id' => $reservation, 'caller' => 'ai', 'operation_id' => $key,
                'request_hash' => $hash, 'account_ref' => $id, 'amount_minor' => 1, 'currency' => 'XCR', 'purpose' => 'ai',
                'state' => $state, 'lease_until' => now()->subMinute()]);
            DB::table('bil_reservation_routing')->insert(['reservation_id' => $reservation, 'canonical_version' => 'v1',
                'financial_owner' => 'legacy', 'caller_service' => 'ai', 'account_id' => $id, 'external_reserve_key' => $key,
                'canonical_request_hash' => $hash, 'state' => $state, 'lease_expires_at' => now(), 'reserved_credits_minor' => '1']);
            try {
                app(LegacyCreditBalanceMigrator::class)->migrate($id);
                self::fail('An unresolved hold was migrated');
            } catch (DomainException $e) {
                self::assertSame('active_or_expired_holds_exist', $e->getMessage());
                self::assertSame(409, $e->getCode());
            }
            self::assertSame('123.4500', $this->balance($id));
            // Simulate a writer change while an N-1 operation is in flight.
            CutoverJournal::record($id, 'tariffler', null, null);
            self::assertSame('legacy', app(OperationOwnerRouter::class)->forReservation($reservation, 'ai'));
            self::assertSame('released', app(SettleReservation::class)->release('ai', $reservation)->state);
        });
    }

    public function test_cutback_nets_refunded_purchase_expiry_debit_credit_and_transfer_before_voiding(): void
    {
        [$account, $owner, $pool, $fixture] = $this->account('tutor', 'tutor');
        $this->platform(function () use ($account, $owner, $pool, $fixture) {
            $migration = app(LegacyCreditBalanceMigrator::class);
            $migrated = $migration->migrate($account);
            $ledger = app(GrantLedger::class);
            $source = new Ref('edufy', 'purchase', (string) Str::uuid7());
            $issue = function (string $amount, ?DateTimeImmutable $expires = null) use ($fixture, $pool, $owner, $source, $ledger) {
                $args = [(string) Str::uuid7(), $owner, '1', $amount, new DateTimeImmutable('-2 days'), $expires, $source];

                return TarifflerPoolRefRepository::result($ledger->issueGrant(
                    $fixture->proof(GrantLedger::ISSUE_GRANT, $pool, 0, GrantLedger::issueInput(...$args)), ...$args));
            };
            $issue('100000');
            $cashRefund = $issue('5000000');
            $at = new DateTimeImmutable;
            $args = [$pool, $at, 'cash_refund', $source];
            TarifflerPoolRefRepository::result($ledger->voidGrant($fixture->proof(GrantLedger::VOID_GRANT, $cashRefund, 0,
                GrantLedger::voidInput(...$args)), ...$args));
            $expires = $issue('30000', new DateTimeImmutable('-1 day'));
            TarifflerPoolRefRepository::result($ledger->expireGrant($fixture->proof(GrantLedger::EXPIRE_GRANT, $expires, 0,
                GrantLedger::expiryInput($pool, $at)), $pool, $at));
            $recipient = new Ref('edufy', 'tutor', (string) Str::uuid7());
            $otherPool = $fixture->grant($recipient, 'ai.credits', '1');
            $args = [$otherPool, $recipient, '5000', new DateTimeImmutable, [$migrated]];
            TarifflerPoolRefRepository::result($ledger->transferGrant($fixture->proof(GrantLedger::TRANSFER_GRANT, $pool, 0,
                GrantLedger::transferInput(...$args)), ...$args));
            // Retained settlement and correction history as written by Tariffler.
            foreach (['usage_settle' => '10000', 'usage_correct' => '-1'] as $kind => $used) {
                DB::transaction(function () use ($kind, $used, $pool, $migrated, $source) {
                    DB::table('trf_movements')->insert(['space_id' => config('tariffler.space_id'), 'effect_key' => (string) Str::uuid7(),
                        'kind' => $kind, 'source_ref' => $source->key(), 'pool_id' => $pool, 'grant_id' => $migrated, 'delta_used' => $used]);
                    DB::update('UPDATE trf_grants SET used = used + ? WHERE id = ?', [$used, $migrated]);
                    DB::update('UPDATE trf_pool_balances SET used = used + ? WHERE pool_id = ?', [$used, $pool]);
                });
            }
            // A second PostgreSQL session must be unable to take a spending lock between reconciliation and void.
            $blocked = false;
            $attempted = false;
            $contender = DB::connection('commerce::direct');
            DB::listen(static function ($query) use ($contender, $migrated, &$blocked, &$attempted) {
                if ($attempted || ! str_contains($query->sql, 'sum(delta_granted)')) {
                    return;
                }
                $attempted = true;
                try {
                    $contender->transaction(fn () => $contender->table('trf_grants')->where('id', $migrated)->lock('for update nowait')->sole());
                } catch (QueryException $error) {
                    if ($error->getCode() !== '55P03') {
                        throw $error;
                    }
                    $blocked = true;
                }
            });
            $receipt = $migration->rollback($account);
            self::assertTrue($blocked);
            self::assertSame('131.9501', $this->balance($account));
            self::assertSame('0', $this->available($pool));
            self::assertSame('5001', $this->available($otherPool));
            self::assertSame($receipt, DB::table('trf_movements')->where(['grant_id' => $migrated, 'kind' => 'grant_void'])
                ->selectRaw("source_ref->>'external_id' as receipt")->first()->receipt);
            self::assertSame('5000000', DB::table('trf_movements')->where(['grant_id' => $cashRefund, 'kind' => 'grant_void'])->value('delta_expired'));
            self::assertSame($receipt, $migration->rollback($account));
        });
    }

    public function test_ledger_mismatch_aborts_before_voiding_or_switching_owner(): void
    {
        [$account, $holder, $pool] = $this->account('ministry', 'ministry');
        $this->platform(function () use ($account, $holder, $pool) {
            $migrator = app(LegacyCreditBalanceMigrator::class);
            $grant = $migrator->migrate($account);
            DB::table('trf_movements')->insert(['space_id' => config('tariffler.space_id'), 'effect_key' => (string) Str::uuid7(),
                'kind' => 'usage_correct', 'source_ref' => $holder->key(), 'pool_id' => $pool, 'grant_id' => $grant, 'delta_used' => '-1']);
            try {
                $migrator->rollback($account);
                self::fail('Unreconciled balance transferred');
            } catch (DomainException $error) {
                self::assertSame('cutback_ledger_mismatch', $error->getMessage());
            }
            self::assertSame('0.0000', $this->balance($account));
            self::assertSame('tariffler', CutoverJournal::entry($account)->writer_owner);
            self::assertNull(CutoverJournal::entry($account)->rollback_receipt_id);
            self::assertNull(DB::table('trf_grants')->where('id', $grant)->soleValue('voided_at'));
        });
    }

    private function account(string $type, string $alias): array
    {
        $fixture = new TarifflerP61Fixture;
        $fixture->install();

        return $this->platform(function () use ($type, $alias, $fixture) {
            $holder = new Ref('edufy', $alias, (string) Str::uuid7());
            $id = (string) Str::uuid7();
            DB::table('bil_credit_accounts')->insert(['id' => $id, 'holder_type' => $type, 'holder_id' => $holder->externalId, 'balance' => '123.4500']);
            $pool = app(TarifflerPoolRefRepository::class)->ensure(config('tariffler.space_id'), $holder, 'ai_credits', 'ai.credits',
                PoolMode::FiniteGrants, new FundingCalendar(new Ref('edufy', 'calendar', 'monthly'), '1', 'UTC'), $fixture->proof(...));

            return [$id, $holder, $pool, $fixture];
        });
    }

    private function platform(callable $work): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $work);
    }

    private function balance(string $id): string
    {
        return DB::table('bil_credit_accounts')->where('id', $id)->soleValue('balance');
    }

    private function available(string $pool): string
    {
        return app(GrantLedger::class)->remaining(config('tariffler.space_id'), $pool, new DateTimeImmutable)['available'];
    }
}
