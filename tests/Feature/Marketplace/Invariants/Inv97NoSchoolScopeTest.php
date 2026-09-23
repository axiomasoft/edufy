<?php

declare(strict_types=1);

use Government\Infrastructure\Isolation\GovernmentPerimeterModelList;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Infrastructure\Isolation\MarketplacePerimeterModelList;

uses()->group('MarketplaceInvariants');

describe('MarketplaceInvariants inv 97', function (): void {
    it('detector finds zero school_id mentions in mkt migrations', function (): void {
        expect(MarketplacePerimeterModelList::migrationSchoolIdViolations())->toBe([]);
    });

    it('lists every mkt model explicitly for inv 80 perimeter', function (): void {
        $models = MarketplacePerimeterModelList::models();

        expect($models)->toHaveCount(9)
            ->and($models)->toContain(MktPurchase::class);
    });

    it('includes marketplace perimeter models in government inv 80 list', function (): void {
        $gov = GovernmentPerimeterModelList::models();
        foreach (MarketplacePerimeterModelList::models() as $model) {
            expect($gov)->toContain($model);
        }
    });

    it('negative ritual: deliberate perimeter reference is caught by scan', function (): void {
        $sample = '<?php namespace Bad; use Marketplace\Domain\Market\Models\MktPurchase; class X { public function run() { return MktPurchase::query()->count(); } }';

        expect(MarketplacePerimeterModelList::scanForViolations(source: $sample))
            ->toContain(MktPurchase::class);
    });
});
