<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Cutover;

use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use DateTimeImmutable;
use DomainException;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Storage\QuotaStore;

final readonly class LegacyCreditBalanceMigrator
{
    public function __construct(private OperationOwnerRouter $router, private EntitlementBridge $bridge,
        private GrantLedger $ledger, private QuotaStore $quotas) {}

    public function migrate(string $accountRef): ?string
    {
        EdufyDispatchEgress::assertTx0();
        $account = $this->router->account($accountRef);
        $holder = $this->router->holder($account);
        [$pool] = $this->bridge->funding($holder);
        $minor = bcmul((string) $account->balance, '10000', 0);
        $operation = (string) Str::uuid7();
        $source = new Ref('edufy', 'cutover', $operation);
        $at = CommandJournal::now(CentralConnection::database());
        $args = [$operation, $holder, '1', $minor, $at, null, $source, null, 100];
        $proof = bccomp($minor, '0', 0) > 0
            ? $this->proof($source, GrantLedger::ISSUE_GRANT, $pool, GrantLedger::issueInput(...$args)) : null;

        return CutoverJournal::atomic(function ($db) use ($account, $minor, $pool, $holder, $operation, $args, $proof) {
            $locked = $this->router->account($account->id, true);
            $journal = CutoverJournal::entry($locked->id);
            if ($journal?->writer_owner === 'tariffler') {
                return $journal->grant_uuid;
            }
            if ($db->table('bil_reservations')->where('account_ref', $locked->id)->whereIn('state', ['reserved', 'expired'])->exists()) {
                throw new DomainException('active_or_expired_holds_exist', 409);
            }
            if ($this->router->holder($locked) != $holder || $this->bridge->funding($holder)[0] !== $pool
                || bccomp($minor, '0', 0) < 0 || $minor !== bcmul((string) $locked->balance, '10000', 0)) {
                throw new DomainException('cutover_snapshot_changed', 409);
            }
            // GrantLedger's CommandJournal participates in the caller's commerce transaction.
            $grant = $proof === null ? null : TarifflerPoolRefRepository::result($this->ledger->issueGrant($proof, ...$args));
            $this->adjust($db, $locked, bcsub('0', (string) $locked->balance, 4), $operation);
            CutoverJournal::record($locked->id, 'tariffler', $grant, null);

            return $grant;
        });
    }

    public function rollback(string $accountRef): string
    {
        EdufyDispatchEgress::assertTx0();
        $db = CentralConnection::database();
        $account = $this->router->account($accountRef);
        $holder = $this->router->holder($account);
        [, $pools] = $this->bridge->funding($holder);
        $space = config('tariffler.space_id');
        $receipt = (string) Str::uuid7();
        $source = new Ref('edufy', 'cutback', $receipt);
        $at = CommandJournal::now($db);
        $proofs = [];
        $grants = $db->table('trf_grants')->where('space_id', $space)->whereIn('pool_id', $pools);
        foreach ((clone $grants)->whereNull('voided_at')->get() as $grant) {
            $proofs[$grant->id] = $this->proof($source, GrantLedger::VOID_GRANT, $grant->id,
                GrantLedger::voidInput($grant->pool_id, $at, 'legacy_cutback', $source));
        }

        return CutoverJournal::atomic(function ($db) use ($account, $holder, $pools, $space, $receipt, $source, $at, $proofs, $grants) {
            $locked = $this->router->account($account->id, true);
            $journal = CutoverJournal::entry($locked->id);
            if ($journal?->writer_owner !== 'tariffler') {
                return $journal?->rollback_receipt_id ?? throw new DomainException('account_not_migrated', 409);
            }
            if ($this->router->holder($locked) != $holder || bccomp((string) $locked->balance, '0', 4) !== 0) {
                throw new DomainException('legacy_balance_changed', 409);
            }
            // Exclusive space fence excludes both new grant issuance and concurrent reservations.
            $db->table('trf_spaces')->where('id', $space)->lockForUpdate()->sole();
            if ($this->bridge->funding($holder)[1] !== $pools) {
                throw new DomainException('cutback_pools_changed', 409);
            }
            $parts = $db->table('trf_reservation_parts')->where('space_id', $space)->whereIn('pool_id', $pools)->select('reservation_id');
            $routes = $db->table('bil_reservation_routing')->where(['account_id' => $account->id, 'financial_owner' => 'tariffler'])
                ->select('reservation_id');
            $open = $db->table('trf_reservations')->where('space_id', $space)
                ->whereIn('id', $parts)
                ->whereIn('state', ['held', 'dispatching', 'pending_reconciliation'])->orderBy('id')->lockForUpdate()->first()
                ?? $db->table('trf_reservations')->where('space_id', $space)
                    ->whereIn('id', $routes)
                    ->whereIn('state', ['held', 'dispatching', 'pending_reconciliation'])->orderBy('id')->lockForUpdate()->first();
            if ($open !== null) {
                throw new DomainException('open_tariffler_reservations', 409);
            }
            $this->quotas->lockPools($db, $space, $pools);
            $rows = (clone $grants)->orderBy('pool_id')->orderBy('id')->lockForUpdate()->get();
            $cutbackSnapshotAt = CommandJournal::now($db);
            $active = '0';
            $void = [];
            $ids = [];
            foreach ($rows as $grant) {
                $free = QuotaStore::free($grant);
                if ($grant->held !== '0' || $grant->frozen !== '0' || bccomp($free, '0', 0) < 0) {
                    throw new DomainException('grant_encumbered', 409);
                }
                $priorVoid = Ref::fromKey($grant->void_source_ref);
                if ($priorVoid?->namespace === 'edufy' && $priorVoid->type === 'cutback') {
                    if ($free !== '0') {
                        throw new DomainException('prior_cutback_balance_conflict', 409);
                    }

                    continue;
                }
                $ids[] = $grant->id;
                if ($grant->voided_at !== null || ($grant->expires_at !== null && new DateTimeImmutable($grant->expires_at) <= $cutbackSnapshotAt)) {
                    if ($free !== '0') {
                        throw new DomainException('unposted_grant_closure', 409);
                    }

                    continue;
                }
                if (! isset($proofs[$grant->id]) || new DateTimeImmutable($grant->starts_at) > $at) {
                    throw new DomainException('cutback_snapshot_changed', 409);
                }
                $active = bcadd($active, $free, 0);
                $void[] = $grant;
            }
            // Signed ledger deltas cover issues and transfers, debits and credit refunds,
            // expiries, commercial voids and monetary refund freeze commits.
            $movements = $db->table('trf_movements')->where('space_id', $space)->whereIn('pool_id', $pools)->whereIn('grant_id', $ids)
                ->where('posted_at', '<', CatalogStore::timestamp($cutbackSnapshotAt))
                ->whereRaw("NOT (kind = 'grant_void' AND source_ref->>'namespace' = 'edufy' AND source_ref->>'type' = 'cutback')")
                ->selectRaw('coalesce(sum(delta_granted), 0) as granted, coalesce(sum(delta_used), 0) as used, coalesce(sum(delta_expired), 0) as expired')
                ->first();
            $transferable = bcsub(bcsub($movements->granted, $movements->used, 0), $movements->expired, 0);
            if ($transferable !== $active) {
                throw new DomainException('cutback_ledger_mismatch', 409);
            }
            foreach ($void as $grant) {
                TarifflerPoolRefRepository::result($this->ledger->voidGrant($proofs[$grant->id], $grant->pool_id, $at, 'legacy_cutback', $source));
            }
            $this->adjust($db, $locked, bcdiv($transferable, '10000', 4), $receipt);
            CutoverJournal::record($locked->id, 'legacy', $journal->grant_uuid, $receipt);

            return $receipt;
        });
    }

    private function proof(Ref $source, string $action, string $resource, array $input): AdminProof
    {
        $actor = new Ref('edufy', 'service', 'commerce');
        $space = config('tariffler.space_id');
        $op = (string) Str::uuid7();

        return new AdminProof($actor, $source, $space, $action, $resource, $op,
            AdminProof::digest($actor, $source, $space, $action, $resource, $op, 0, $input), new DateTimeImmutable('+5 minutes'));
    }

    private function adjust(PostgresConnection $db, object $account, string $delta, string $receipt): void
    {
        if (bccomp($delta, '0', 4) === 0) {
            return;
        }
        $tail = $db->table('bil_credit_entries')->where('account_id', $account->id)->orderByDesc('seq')->first();
        if ($tail !== null && bccomp($tail->balance_after, (string) $account->balance, 4) !== 0) {
            throw new DomainException('legacy_ledger_mismatch', 409);
        }
        $balance = bcadd((string) $account->balance, $delta, 4);
        app(AuditPort::class)->write(new AuditRecord(
            action: 'billing.ledger.adjustment', objectType: 'credit_account', objectId: $account->id,
            payload: ['delta' => $delta, 'reference_id' => $receipt, 'comment' => 'Tariffler balance transfer']));
        $db->table('bil_credit_entries')->insert(['id' => (string) Str::uuid7(), 'account_id' => $account->id,
            'prev_entry_id' => $tail?->id, 'seq' => ($tail?->seq ?? 0) + 1, 'entry_type' => 'adjustment',
            'delta' => $delta, 'balance_after' => $balance, 'reference_type' => 'tariffler_cutover', 'reference_id' => $receipt,
            'comment' => 'Tariffler balance transfer']);
        $db->table('bil_credit_accounts')->where('id', $account->id)->update(['balance' => $balance, 'updated_at' => now()]);
    }
}
