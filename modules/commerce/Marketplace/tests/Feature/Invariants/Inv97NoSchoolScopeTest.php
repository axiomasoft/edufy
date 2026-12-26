<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Infrastructure\Isolation\MarketplacePerimeterModelList;

uses()->group('MarketplaceInvariants');

describe('MarketplaceInvariants inv 97', function (): void {
    it('detector finds zero school_id mentions in mkt migrations outside mkt_school_portals', function (): void {
        expect(MarketplacePerimeterModelList::migrationSchoolIdViolations())->toBe([]);
        foreach (MarketplacePerimeterModelList::models() as $modelClass) {
            expect(Schema::hasColumn((new $modelClass)->getTable(), 'school_id'))->toBeFalse();
        }
    });

    it('lists every mkt model explicitly for inv 80 perimeter', function (): void {
        $models = MarketplacePerimeterModelList::models();

        expect($models)->toHaveCount(9)
            ->and($models)->toContain(MktPurchase::class);
    });

    // "marketplace models are in the government inv 80 list" asserts a government-owned list; moved to
    // modules/government/Government/tests/Feature/Invariants/Inv80PerimeterTest.php (government acceptance pending).

    it('negative ritual: deliberate perimeter reference is caught by scan', function (): void {
        $sample = '<?php namespace Bad; use Marketplace\Domain\Market\Models\MktPurchase; class X { public function run() { return MktPurchase::query()->count(); } }';

        expect(MarketplacePerimeterModelList::scanForViolations(source: $sample))
            ->toContain(MktPurchase::class);
    });
});
