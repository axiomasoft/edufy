<?php

declare(strict_types=1);

namespace Marketplace\Tests\Feature\Cutover;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Application\Cutover\QualifyMarketplaceMoneyCutover;
use Marketplace\Contracts\Cutover\MarketplaceMoneyCutoverPort;
use Marketplace\Tests\Support\SyntheticP12MarketplaceCutoverWitnesses;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12MarketplaceCutoverWitnesses.php';

final class ExternalMoneyUnknownTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_marketplace_external_money_unknown_holds_payout_until_reconciled_on_pg19(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('19.', $pgVersion);

        $witness = new SyntheticP12MarketplaceCutoverWitnesses;
        $this->app->instance(MarketplaceMoneyCutoverPort::class, $witness);
        $this->app->forgetInstance(QualifyMarketplaceMoneyCutover::class);
        $service = $this->app->make(QualifyMarketplaceMoneyCutover::class);

        $purchaseId = (string) Str::uuid();
        $authorId = (string) Str::uuid();
        $paymentId = (string) Str::uuid();

        $held = $service->qualifySettlement($purchaseId, $authorId, $paymentId, 'pk-lost-1', 20000, 4000, 16000, 'RUB', 'lost_accept');
        self::assertTrue($held->settlementHold);
        self::assertSame('held_unknown_external_no_payout_release', $held->status);

        $reconciled = $service->qualifySettlement($purchaseId, $authorId, $paymentId, 'pk-lost-1', 20000, 4000, 16000, 'RUB', 'confirmed_settled');
        self::assertFalse($reconciled->settlementHold);
        self::assertSame('settled_in_edufy_author_ledger', $reconciled->status);
    }
}
