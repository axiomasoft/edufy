<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Infrastructure\Isolation\BillingPerimeterModelList;
use Government\Infrastructure\Isolation\GovernmentPerimeterModelList;
use Illuminate\Support\Facades\File;

it('lists Billing B2C perimeter models explicitly and via PersonalData discovery', function (): void {
    $models = BillingPerimeterModelList::models();

    expect($models)->toContain(CreditAccount::class)
        ->and($models)->toContain(Invoice::class)
        ->and($models)->toContain(Payment::class)
        ->and(BillingPerimeterModelList::b2cHolderTypes())->toContain('users');
});

it('keeps government contour code free of billing perimeter model references', function (): void {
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
        foreach (BillingPerimeterModelList::scanForViolations(source: $source) as $model) {
            $violations[] = $file->getRelativePathname().' -> '.$model;
        }
    }

    expect($violations)->toBeEmpty('Government code must not reference billing perimeter models: '.implode(', ', $violations));
});

it('flags deliberate billing perimeter violations in scanned source', function (): void {
    $sample = '<?php namespace Gov\\Bad; use Billing\\Domain\\Models\\CreditAccount; class X { public function run() { return CreditAccount::query()->count(); } }';

    expect(BillingPerimeterModelList::scanForViolations(source: $sample))
        ->toContain(CreditAccount::class);
});
