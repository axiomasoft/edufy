<?php

declare(strict_types=1);

namespace Billing\Tests\Feature\Cutover;

use Billing\Application\Cutover\QualifyBilliumMoneyCutover;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Tests\Support\SyntheticP12BilliumCutoverWitnesses;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12BilliumCutoverWitnesses.php';

final class ExternalMoneyUnknownTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_billing_external_money_unknown_and_reconciliation_on_pg16(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('16.', $pgVersion);

        $witness = new SyntheticP12BilliumCutoverWitnesses;
        $this->app->instance(BilliumCutoverQualificationPort::class, $witness);
        $this->app->forgetInstance(QualifyBilliumMoneyCutover::class);
        $service = $this->app->make(QualifyBilliumMoneyCutover::class);

        $accountId = (string) Str::uuid();
        $resId = (string) Str::uuid();
        $hold = $service->reconcileExternalOutcome($accountId, $resId, 'op-lost-ack-1', 'lost_accept', 3200);
        self::assertSame('reserved_unknown_hold', $hold->reservationState);
        self::assertSame('edufy.billing', $hold->writerCustodyOwner);

        $released = $service->reconcileExternalOutcome($accountId, $resId, 'op-reconcile-not-sent', 'proven_not_sent', 3200);
        self::assertSame('released', $released->reservationState);
    }
}
