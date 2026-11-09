<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use Government\Infrastructure\Isolation\GovernmentPerimeterModelList;
use Illuminate\Support\Facades\File;
use Platform\Infrastructure\Isolation\PerimeterModelList;

it('lists AiCore person-level perimeter models explicitly and via PersonalData discovery', function (): void {
    $models = PerimeterModelList::models();

    expect($models)->toContain(KnowledgeMapEntry::class)
        ->and($models)->toContain(AiTaskPayload::class)
        ->and(PerimeterModelList::explicit())->toContain(AiSession::class, AiVlmResult::class);
});

it('keeps government contour code free of perimeter model references', function (): void {
    $violations = [];
    $enforcementPath = (new ReflectionClass(GovernmentPerimeterModelList::class))->getFileName();

    foreach (File::allFiles(base_path('modules/government/Government')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        if ($file->getRealPath() === $enforcementPath) {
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
