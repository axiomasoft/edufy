<?php

declare(strict_types=1);

namespace Marketplace\Tests\Feature\Cutover;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Application\Cutover\QualifyMarketplaceMoneyCutover;
use Marketplace\Contracts\Cutover\MarketplaceMoneyCutoverPort;
use Marketplace\Infrastructure\Billium\BilliumMarketplaceMoneyAdapter;
use Marketplace\Tests\Support\SyntheticP12MarketplaceCutoverWitnesses;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12MarketplaceCutoverWitnesses.php';

final class BilliumCutoverConformanceTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_marketplace_billium_cutover_fails_closed_by_default_and_qualifies_on_pg19(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('19.', $pgVersion);

        self::assertInstanceOf(BilliumMarketplaceMoneyAdapter::class, $this->app->make(MarketplaceMoneyCutoverPort::class));
        $defaultService = $this->app->make(QualifyMarketplaceMoneyCutover::class);
        try {
            $defaultService->qualifySettlement((string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), 'pk-1', 5000, 1000, 4000, 'RUB', 'confirmed_settled');
            self::fail('Expected BilliumMarketplaceMoneyAdapter to fail closed for an unknown purchase');
        } catch (ModelNotFoundException) {
            self::assertSame(0, DB::table('mkt_author_ledger')->count());
        }

        $witness = new SyntheticP12MarketplaceCutoverWitnesses;
        $this->app->instance(MarketplaceMoneyCutoverPort::class, $witness);
        $this->app->forgetInstance(QualifyMarketplaceMoneyCutover::class);
        $service = $this->app->make(QualifyMarketplaceMoneyCutover::class);

        $decision = $service->qualifySettlement((string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), 'pk-settled-1', 12000, 2400, 9600, 'RUB', 'confirmed_settled');
        self::assertTrue($decision->qualified);
        self::assertSame('edufy.marketplace', $decision->writerCustodyOwner);
        self::assertFalse($decision->cutoverAdmitted);
    }
}
