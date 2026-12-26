<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Funding\GrantLedger;

final readonly class TarifflerGrantReceiptRepository
{
    public function __construct(private GrantLedger $ledger) {}

    public function issue(string $pool, string $occurrence, Ref $beneficiary, string $quantity, DateTimeImmutable $from,
        ?DateTimeImmutable $until, Ref $evidence, ?Ref $schedule, int $priority, callable $proof): string
    {
        $key = $pool.':'.$occurrence;
        $args = [$occurrence, $beneficiary, '1', $quantity, $from, $until, $evidence, $schedule, $priority];
        $admin = $proof(GrantLedger::ISSUE_GRANT, $pool, 0, GrantLedger::issueInput(...$args), $occurrence);
        $existing = DB::table('bil_tariffler_grant_receipts')->where('grant_key', $key)->first();
        if ($existing !== null) {
            // Equal occurrence keys in GrantLedger replay even with different input. Check the original grant.
            $matches = DB::table('trf_grants')->where(['space_id' => $admin->spaceId, 'id' => $existing->grant_uuid,
                'pool_id' => $pool, 'initial_minor' => $quantity, 'priority' => $priority, 'beneficiary_ref' => $beneficiary->key(),
                'starts_at' => CatalogStore::timestamp($from), 'expires_at' => $until === null ? null : CatalogStore::timestamp($until)])
                ->exists();

            return $matches ? $existing->grant_uuid : throw new WireException(ErrorCode::Conflict);
        }
        $receipt = $this->ledger->issueGrant($admin, ...$args);
        $uuid = TarifflerPoolRefRepository::result($receipt);
        DB::table('bil_tariffler_grant_receipts')->insert(['grant_key' => $key, 'grant_uuid' => $uuid, 'pool_uuid' => $pool,
            'command_receipt_id' => $receipt->operationKey, 'effective_at' => CatalogStore::timestamp($from),
            'expires_at' => $until === null ? null : CatalogStore::timestamp($until)]);

        return $uuid;
    }

    public function voidGrant(string $key, DateTimeImmutable $effectiveAt, string $reason, Ref $evidence, callable $proof): string
    {
        $row = DB::table('bil_tariffler_grant_receipts')->where('grant_key', $key)->first() ?? throw new WireException(ErrorCode::NotFound);
        $input = GrantLedger::voidInput($row->pool_uuid, $effectiveAt, $reason, $evidence);
        $admin = $proof(GrantLedger::VOID_GRANT, $row->grant_uuid, 0, $input);

        return TarifflerPoolRefRepository::result($this->ledger->voidGrant($admin, $row->pool_uuid, $effectiveAt, $reason, $evidence));
    }
}
