<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use Government\Infrastructure\Isolation\GovernmentPerimeterModelList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Infrastructure\Isolation\PerimeterModelList;

uses(RefreshDatabase::class)->group('KnowledgeBaseInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('KnowledgeBaseInvariants inv 80', function (): void {
    it('lists kb pretraining completions in the explicit perimeter model list', function (): void {
        expect(PerimeterModelList::models())->toContain(KbPretrainingCompletion::class);
    });

    it('detector scan stays clean for government contour sources', function (): void {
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
                if ($model === KbPretrainingCompletion::class) {
                    $violations[] = $file->getRelativePathname();
                }
            }
        }
        expect($violations)->toBeEmpty();
    });

    it('negative ritual: deliberate reference to kb pretraining model is caught by perimeter scan', function (): void {
        $sample = '<?php namespace Gov\\Bad; use ContentStudio\\Domain\\Knowledge\\Models\\KbPretrainingCompletion; class X { public function run() { return KbPretrainingCompletion::query()->count(); } }';
        expect(PerimeterModelList::scanForViolations(source: $sample))
            ->toContain(KbPretrainingCompletion::class);
    });
});
