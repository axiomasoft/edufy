<?php

declare(strict_types=1);

namespace Billing\Tests\Feature\Cutover;

use Billing\Application\Cutover\QualifyBilliumMoneyCutover;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Tests\Support\SyntheticP12BilliumCutoverWitnesses;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12BilliumCutoverWitnesses.php';

final class BilliumCutoverConformanceTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_billing_billium_cutover_fails_closed_by_default_and_preserves_edufy_writer_custody_on_pg16(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('16.', $pgVersion);

        $defaultService = $this->app->make(QualifyBilliumMoneyCutover::class);
        try {
            $defaultService->qualifyParity((string) Str::uuid(), (string) Str::uuid(), 'usage-1', 1000, 'RUB', 2, 1);
            self::fail('Expected UnavailableBilliumCutoverQualification to fail closed');
        } catch (CapabilityUnavailable $e) {
            self::assertStringContainsString('commerce.billing.billium_cutover_qualification', $e->getMessage());
        }

        $witness = new SyntheticP12BilliumCutoverWitnesses;
        $this->app->instance(BilliumCutoverQualificationPort::class, $witness);
        $this->app->forgetInstance(QualifyBilliumMoneyCutover::class);
        $service = $this->app->make(QualifyBilliumMoneyCutover::class);

        $decision = $service->qualifyParity((string) Str::uuid(), (string) Str::uuid(), 'usage-ev-101', 7500, 'RUB', 2, backfillSeq: 1);
        self::assertTrue($decision->qualified);
        self::assertSame('edufy.billing', $decision->writerCustodyOwner);
        self::assertFalse($decision->cutoverAdmitted);
        self::assertSame(SyntheticP12BilliumCutoverWitnesses::WITNESS_KIND, $decision->witnessKind);
    }
}
