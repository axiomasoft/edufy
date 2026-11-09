<?php

declare(strict_types=1);

namespace Marketplace\Tests\Unit\Cutover;

use Marketplace\Application\Cutover\QualifyMarketplaceMoneyCutover;
use Marketplace\Tests\Support\SyntheticP12MarketplaceCutoverWitnesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12MarketplaceCutoverWitnesses.php';

final class ExternalMoneyUnknownTest extends TestCase
{
    public function test_marketplace_unknown_external_money_holds_author_payout_and_purchase_settlement(): void
    {
        $witness = new SyntheticP12MarketplaceCutoverWitnesses;
        $service = new QualifyMarketplaceMoneyCutover($witness);

        $unknown = $service->qualifySettlement('purch-u1', 'author-1', 'pay-u1', 'payout-key-1', 15000, 3000, 12000, 'RUB', 'timeout_unknown');
        self::assertTrue($unknown->settlementHold);
        self::assertSame('held_unknown_external_no_payout_release', $unknown->status);
        self::assertSame('edufy.marketplace', $unknown->writerCustodyOwner);

        // Replay with same payoutKey and status is idempotent
        $replay = $service->qualifySettlement('purch-u1', 'author-1', 'pay-u1', 'payout-key-1', 15000, 3000, 12000, 'RUB', 'timeout_unknown');
        self::assertTrue($replay->replayed);

        // Reusing payoutKey for different purchase/amount fails closed
        $this->expectException(RuntimeException::class);
        $service->qualifySettlement('purch-other', 'author-1', 'pay-u1', 'payout-key-1', 99000, 9000, 90000, 'RUB', 'timeout_unknown');
    }
}
