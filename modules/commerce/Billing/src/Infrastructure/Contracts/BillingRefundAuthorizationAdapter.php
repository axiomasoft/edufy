<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Contracts;

use Billing\Contracts\Fulfillment\RefundPreAuthReceipt;
use Billing\Contracts\Fulfillment\RefundPreAuthRequest;
use Billing\Contracts\RefundAuthorizationPort;
use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Storage\QuotaStore;

final readonly class BillingRefundAuthorizationAdapter implements RefundAuthorizationPort
{
    public function __construct(private GrantLedger $ledger, private QuotaStore $store) {}

    /** Join the caller's commerce transaction so grant mutations and the Marketplace receipt commit together. */
    public static function atomic(callable $work): mixed
    {
        $previous = config('tariffler.connection');
        config(['tariffler.connection' => DB::getDefaultConnection()]);
        try {
            return DB::transaction($work);
        } finally {
            config(['tariffler.connection' => $previous]);
        }
    }

    public static function proof(string $key, string $action, string $resource, array $input, int $revision = 0): AdminProof
    {
        $actor = new Ref('edufy', 'service', 'commerce');
        $source = new Ref('edufy', 'checkout', $key);
        $space = config('tariffler.space_id');
        $op = Uuid::uuid5(Uuid::NAMESPACE_URL, $key.'/'.$action)->toString();

        return new AdminProof($actor, $source, $space, $action, $resource, $op,
            AdminProof::digest($actor, $source, $space, $action, $resource, $op, $revision, $input),
            new DateTimeImmutable('+5 minutes'));
    }

    public function preAuthorizeAndFreezeRefund(RefundPreAuthRequest $request): RefundPreAuthReceipt
    {
        return self::atomic(function () use ($request): RefundPreAuthReceipt {
            $db = $this->store->connection();
            $space = config('tariffler.space_id');
            $this->store->policyEpoch($db, $space, lock: true);
            $grants = DB::table('trf_grants')->where('space_id', $space);
            $original = (clone $grants)->where('id', $request->grantId)->sole();
            $this->store->lockPools($db, $space, [$original->pool_id]);
            $grant = $this->store->lockGrant($db, $space, $original->pool_id, $original->id);
            while ($grant->voided_at !== null) {
                $next = (clone $grants)->where('replaced_grant_id', $grant->id)->where('pool_id', $grant->pool_id)
                    ->where('amendment_ref', 'like', 'refund:%')->lockForUpdate()->first();
                if ($next === null) {
                    return new RefundPreAuthReceipt(null, 0, 0, 0, 'grant_voided');
                }
                $grant = $next;
            }
            $activeHold = DB::table('trf_reservation_parts as p')->join('trf_reservations as r', 'r.id', '=', 'p.reservation_id')
                ->whereColumn('r.space_id', 'p.space_id')->where(['p.space_id' => $space, 'p.grant_id' => $grant->id])
                ->whereIn('r.state', ['held', 'dispatching', 'pending_reconciliation'])->exists();
            if ($activeHold || bccomp($grant->held, '0', 0) > 0) {
                return new RefundPreAuthReceipt(null, 0, 0, 0, 'refund_blocked_by_active_reservation_hold');
            }
            $unused = QuotaStore::free($grant);
            $max = (int) bcdiv(bcmul((string) $request->lineTotalMinor, $unused, 0), $original->initial_minor, 0);
            if ($request->requestedAmountMinor > $max || bccomp($grant->frozen, '0', 0) !== 0) {
                return new RefundPreAuthReceipt(null, 0, $max, 0, 'requested_amount_exceeds_unused_prorata');
            }
            $ref = new Ref('edufy', 'refund', $request->refundReference);
            $args = [$grant->pool_id, $unused, 'checkout_refund', $ref];
            $proof = self::proof($request->refundReference, GrantLedger::PREPARE_REFUND_FREEZE, $grant->id,
                GrantLedger::refundFreezeInput(...$args));
            $receipt = $this->ledger->prepareRefundFreeze($proof, ...$args);
            if (isset($receipt->resultBody['reason'])) {
                return new RefundPreAuthReceipt(null, 0, $max, 0, $receipt->resultBody['reason']);
            }
            $tax = bcdiv(bcmul((string) $request->taxMinor, (string) $request->requestedAmountMinor, 0),
                (string) $request->lineTotalMinor, 0);

            return new RefundPreAuthReceipt(TarifflerPoolRefRepository::result($receipt), (int) $unused, $max, (int) $tax);
        });
    }

    public function releaseFreeze(string $freezeToken, string $reason): void
    {
        self::atomic(function () use ($freezeToken, $reason): void {
            $row = DB::table('trf_grant_freezes')->where('space_id', config('tariffler.space_id'))->where('id', $freezeToken)->sole();
            $args = [$row->pool_id, $freezeToken, $reason, new Ref('edufy', 'refund_freeze', $freezeToken)];
            $proof = self::proof($freezeToken, GrantLedger::RELEASE_REFUND_FREEZE, $row->grant_id, GrantLedger::releaseFreezeInput(...$args));
            TarifflerPoolRefRepository::result($this->ledger->releaseRefundFreeze($proof, ...$args));
        });
    }
}
