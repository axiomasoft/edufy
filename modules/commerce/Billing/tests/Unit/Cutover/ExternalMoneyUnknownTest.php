<?php

declare(strict_types=1);

namespace Billing\Tests\Unit\Cutover;

use Billing\Application\Cutover\QualifyBilliumMoneyCutover;
use Billing\Tests\Support\SyntheticP12BilliumCutoverWitnesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12BilliumCutoverWitnesses.php';

final class ExternalMoneyUnknownTest extends TestCase
{
    public function test_external_money_unknown_and_lost_accept_hold_reservation_until_explicit_reconcile(): void
    {
        $witness = new SyntheticP12BilliumCutoverWitnesses;
        $service = new QualifyBilliumMoneyCutover($witness);

        $unknown = $service->reconcileExternalOutcome('acc-1', 'res-unk-1', 'op-1', 'timeout_unknown', 4000);
        self::assertSame('held_unknown_pending_reconcile', $unknown->status);
        self::assertSame('reserved_unknown_hold', $unknown->reservationState);
        self::assertSame('edufy.billing', $unknown->writerCustodyOwner);
        self::assertFalse($unknown->cutoverAdmitted);

        $lostAccept = $service->reconcileExternalOutcome('acc-1', 'res-unk-2', 'op-2', 'lost_accept', 5000);
        self::assertSame('reserved_unknown_hold', $lostAccept->reservationState);

        // Reconciling unknown to confirmed_settled captures once
        $settled = $service->reconcileExternalOutcome('acc-1', 'res-unk-1', 'op-1-reconcile', 'confirmed_settled', 4000);
        self::assertSame('reconciled_captured', $settled->status);
        self::assertSame('captured', $settled->reservationState);

        // Captured reservation cannot later be released as proven_not_sent
        $this->expectException(RuntimeException::class);
        $service->reconcileExternalOutcome('acc-1', 'res-unk-1', 'op-1-late-release', 'proven_not_sent', 4000);
    }
}
