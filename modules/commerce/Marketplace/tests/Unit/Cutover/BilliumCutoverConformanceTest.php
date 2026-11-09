<?php

declare(strict_types=1);

namespace Marketplace\Tests\Unit\Cutover;

use Edufy\Runtime\CapabilityUnavailable;
use InvalidArgumentException;
use Marketplace\Application\Cutover\QualifyMarketplaceMoneyCutover;
use Marketplace\Infrastructure\Unavailable\Domain\UnavailableMarketplaceMoneyCutover;
use Marketplace\Tests\Support\SyntheticP12MarketplaceCutoverWitnesses;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12MarketplaceCutoverWitnesses.php';

final class BilliumCutoverConformanceTest extends TestCase
{
    public function test_unavailable_marketplace_money_cutover_fails_closed(): void
    {
        $service = new QualifyMarketplaceMoneyCutover(new UnavailableMarketplaceMoneyCutover);

        $this->expectException(CapabilityUnavailable::class);
        $service->qualifySettlement('purch-1', 'author-1', 'pay-1', 'payout-1', 10000, 2000, 8000, 'RUB', 'confirmed_settled');
    }

    public function test_marketplace_split_conservation_and_writer_custody_under_billium_cutover_candidate(): void
    {
        $witness = new SyntheticP12MarketplaceCutoverWitnesses;
        $service = new QualifyMarketplaceMoneyCutover($witness);

        // Broken split conservation (commission + net != gross) fails closed
        try {
            $service->qualifySettlement('purch-1', 'author-1', 'pay-1', 'payout-1', 10000, 2000, 7500, 'RUB', 'confirmed_settled');
            self::fail('Expected split conservation failure');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('split_conservation', $e->getMessage());
        }

        $settled = $service->qualifySettlement('purch-1', 'author-1', 'pay-1', 'payout-1', 10000, 2000, 8000, 'RUB', 'confirmed_settled');
        self::assertTrue($settled->qualified);
        self::assertSame('settled_in_edufy_author_ledger', $settled->status);
        self::assertFalse($settled->settlementHold);
        self::assertSame('edufy.marketplace', $settled->writerCustodyOwner);
        self::assertFalse($settled->cutoverAdmitted);
        self::assertSame(SyntheticP12MarketplaceCutoverWitnesses::WITNESS_KIND, $settled->witnessKind);
    }
}
