<?php

declare(strict_types=1);

namespace Billing\Tests\Unit\Cutover;

use Billing\Application\Cutover\QualifyBilliumMoneyCutover;
use Billing\Infrastructure\Unavailable\Domain\UnavailableBilliumCutoverQualification;
use Billing\Tests\Support\SyntheticP12BilliumCutoverWitnesses;
use Edufy\Runtime\CapabilityUnavailable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12BilliumCutoverWitnesses.php';

final class BilliumCutoverConformanceTest extends TestCase
{
    public function test_unavailable_billium_cutover_qualification_fails_closed(): void
    {
        $service = new QualifyBilliumMoneyCutover(new UnavailableBilliumCutoverQualification);

        $this->expectException(CapabilityUnavailable::class);
        $service->qualifyParity('acc-1', 'res-1', 'usage-1', 1500, 'RUB', 2, 1);
    }

    public function test_billium_adapter_parity_units_precision_backfill_and_custody_preservation(): void
    {
        $witness = new SyntheticP12BilliumCutoverWitnesses;
        $service = new QualifyBilliumMoneyCutover($witness);

        // Non-RUB or wrong precision scale fails closed
        try {
            $service->qualifyParity('acc-1', 'res-1', 'usage-1', 1500, 'USD', 2, 1);
            self::fail('Expected currency rejection');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('rub_minor', $e->getMessage());
        }

        $decision = $service->qualifyParity('acc-1', 'res-1', 'usage-1', 2500, 'RUB', 2, backfillSeq: 1, cutoverAdmitted: false);
        self::assertTrue($decision->qualified);
        self::assertSame('edufy.billing', $decision->writerCustodyOwner);
        self::assertFalse($decision->cutoverAdmitted);
        self::assertSame(SyntheticP12BilliumCutoverWitnesses::WITNESS_KIND, $decision->witnessKind);

        // Exact replay returns replayed=true
        $replay = $service->qualifyParity('acc-1', 'res-1', 'usage-1', 2500, 'RUB', 2, backfillSeq: 1, cutoverAdmitted: false);
        self::assertTrue($replay->replayed);

        // Out-of-order backfill sequence is rejected
        $this->expectException(RuntimeException::class);
        $service->qualifyParity('acc-1', 'res-2', 'usage-2', 3000, 'RUB', 2, backfillSeq: 1);
    }
}
