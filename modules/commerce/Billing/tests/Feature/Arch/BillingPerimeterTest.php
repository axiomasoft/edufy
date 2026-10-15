<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Infrastructure\Isolation\BillingPerimeterModelList;

// C4.1: relocated from tests/Arch/BillingPerimeterTest.php. Its "government contour free of Billing perimeter models"
// case is replaced by isolation government (A5.2, ledger a5_2); the commerce-owned listing rules stay here.
it('lists Billing B2C perimeter models explicitly and via PersonalData discovery', function (): void {
    $models = BillingPerimeterModelList::models();

    expect($models)->toContain(CreditAccount::class)
        ->and($models)->toContain(Invoice::class)
        ->and($models)->toContain(Payment::class)
        ->and(BillingPerimeterModelList::b2cHolderTypes())->toContain('users');
});

it('flags deliberate billing perimeter violations in scanned source', function (): void {
    $sample = '<?php namespace Gov\\Bad; use Billing\\Domain\\Models\\CreditAccount; class X { public function run() { return CreditAccount::query()->count(); } }';

    expect(BillingPerimeterModelList::scanForViolations(source: $sample))
        ->toContain(CreditAccount::class);
});
