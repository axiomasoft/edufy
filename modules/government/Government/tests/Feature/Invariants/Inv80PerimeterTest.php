<?php

declare(strict_types=1);

use AiCore\Domain\Models\KnowledgeMapEntry;
use Government\Domain\Showcase\GovSourceRegistry;
use Government\Infrastructure\Isolation\GovernmentPerimeterModelList;
use Illuminate\Support\Facades\File;

uses()->group('GovernmentInvariants');

describe('GovernmentInvariants inv 80', function (): void {
    it('lists government perimeter models explicitly including knowledge map and billing carriers', function (): void {
        $models = GovernmentPerimeterModelList::models();

        expect($models)->toContain(KnowledgeMapEntry::class)
            ->and(GovernmentPerimeterModelList::tableTokens())->toContain('idt_student_profiles');
    });

    // Moved from commerce Marketplace Inv97 (C4.1-U8c): the government list is government-owned, so the cross-service
    // "marketplace carriers are inside the inv 80 perimeter" check lives here; names are strings (no commerce import).
    it('includes marketplace perimeter models in government inv 80 list', function (): void {
        $gov = GovernmentPerimeterModelList::models();
        foreach ([
            'Marketplace\\Domain\\Market\\Models\\MktAuthorProfile',
            'Marketplace\\Domain\\Market\\Models\\MktListing',
            'Marketplace\\Domain\\Market\\Models\\MktSubmission',
            'Marketplace\\Domain\\Market\\Models\\MktPurchase',
            'Marketplace\\Domain\\Market\\Models\\MktLiveSession',
            'Marketplace\\Domain\\Market\\Models\\MktAuthorLedgerEntry',
            'Marketplace\\Domain\\Market\\Models\\MktPartnerAgreement',
            'Marketplace\\Domain\\Market\\Models\\MktCommissionScheduleEntry',
            'Marketplace\\Domain\\Live\\Models\\MktRecordingDestruction',
        ] as $model) {
            expect($gov)->toContain($model);
        }
    });

    it('detector keeps modules/government/Government free of perimeter model references', function (): void {
        $violations = [];
        foreach (File::allFiles(base_path('modules/government/Government')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if (str_contains($file->getPathname(), 'GovernmentPerimeterModelList.php')) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (! is_string($source)) {
                continue;
            }
            foreach (GovernmentPerimeterModelList::scanForViolations(source: $source) as $hit) {
                $violations[] = $file->getRelativePathname().' -> '.$hit;
            }
        }

        expect($violations)->toBeEmpty('Government code must not reference isolation perimeter: '.implode(', ', $violations));
    });

    it('gov source registry rejects perimeter models as vitrine sources', function (): void {
        $registry = app(GovSourceRegistry::class);

        expect($registry->isPerimeterForbidden(modelClass: KnowledgeMapEntry::class))->toBeTrue()
            ->and(fn () => $registry->assertRegisterable(modelClass: KnowledgeMapEntry::class))
            ->toThrow(InvalidArgumentException::class);
    });

    it('negative ritual: deliberate perimeter reference is caught by scan', function (): void {
        $sample = '<?php namespace Gov\\Bad; use AiCore\\Domain\\Models\\KnowledgeMapEntry; class X { public function run() { return KnowledgeMapEntry::query()->count(); } }';

        expect(GovernmentPerimeterModelList::scanForViolations(source: $sample))
            ->toContain(KnowledgeMapEntry::class);
    });
});
