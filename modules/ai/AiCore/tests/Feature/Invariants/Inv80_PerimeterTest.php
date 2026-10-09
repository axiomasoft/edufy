<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use Government\Infrastructure\Isolation\GovernmentPerimeterModelList;
use Illuminate\Support\Facades\File;
use Platform\Infrastructure\Isolation\PerimeterModelList;

uses()->group('AiCoreInvariants');

describe('AiCoreInvariants inv 80', function (): void {
    it('lists AiCore person-level perimeter models explicitly and via PersonalData discovery', function (): void {
        $models = PerimeterModelList::models();

        expect($models)->toContain(KnowledgeMapEntry::class)
            ->and($models)->toContain(AiTaskPayload::class);
    });

    it('keeps government contour code free of perimeter model references', function (): void {
        $violations = [];
        $enforcementPath = (new ReflectionClass(GovernmentPerimeterModelList::class))->getFileName();
        foreach (File::allFiles(base_path('modules/government/Government')) as $file) {
            if ($file->getExtension() !== 'php' || $file->getRealPath() === $enforcementPath) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (! is_string($source)) {
                continue;
            }
            foreach (PerimeterModelList::scanForViolations(source: $source) as $model) {
                $violations[] = $file->getRelativePathname().' -> '.$model;
            }
        }

        expect($violations)->toBeEmpty('Government code must not reference isolation perimeter models: '.implode(', ', $violations));
    });

    it('flags deliberate perimeter violations in scanned source', function (): void {
        $sample = '<?php namespace Gov\\Bad; use AiCore\\Domain\\Models\\KnowledgeMapEntry; class X { public function run() { return KnowledgeMapEntry::query()->count(); } }';

        expect(PerimeterModelList::scanForViolations(source: $sample))
            ->toContain(KnowledgeMapEntry::class);
    });
});
