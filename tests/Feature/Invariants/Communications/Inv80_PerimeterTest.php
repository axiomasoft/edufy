<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Government\Infrastructure\Isolation\GovernmentPerimeterModelList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Messenger\Domain\Models\ChannelMeta;
use Moderation\Domain\Models\Report;
use Platform\Infrastructure\Isolation\CommunicationsPerimeterModelList;
use Social\Domain\Models\PostMeta;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 80', function (): void {
    it('lists communications perimeter models explicitly and via PersonalData discovery', function (): void {
        $models = CommunicationsPerimeterModelList::models();
        expect($models)->toContain(ChannelMeta::class)
            ->and($models)->toContain(PostMeta::class)
            ->and($models)->toContain(Report::class);
    });

    it('keeps government contour code free of communications perimeter model references', function (): void {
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
            foreach (CommunicationsPerimeterModelList::scanForViolations(source: $source) as $model) {
                $violations[] = $file->getRelativePathname().' -> '.$model;
            }
        }
        expect($violations)->toBeEmpty('Government code must not reference communications perimeter models: '.implode(', ', $violations));
    });

    it('flags deliberate perimeter violations in scanned source', function (): void {
        $sample = '<?php namespace Gov\\Bad; use Social\\Domain\\Models\\PostMeta; class X { public function run() { return PostMeta::query()->count(); } }';
        expect(CommunicationsPerimeterModelList::scanForViolations(source: $sample))
            ->toContain(PostMeta::class);
    });
});
