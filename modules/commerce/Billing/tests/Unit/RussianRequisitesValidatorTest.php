<?php

declare(strict_types=1);

use Billing\Application\Profiles\UpsertBillingProfile;
use Billing\Domain\Enums\LegalEntityKind;
use Billing\Domain\Enums\LegalEntityOwnerType;
use Billing\Domain\Enums\LegalEntityStatus;
use Billing\Domain\Enums\RussianAccountKind;
use Billing\Domain\Enums\TaxRegime;
use Billing\Domain\Exceptions\InvalidRequisitesException;
use Billing\Domain\Models\BillingProfile;
use Billing\Domain\Models\LegalEntity;
use Billing\Domain\Services\RussianRequisitesValidator;

it('checks both INN and registration number control digits', function (string $method, string $valid, string $changed): void {
    $validator = new RussianRequisitesValidator;
    expect($validator->{$method}($valid))->toBeTrue()
        ->and($validator->{$method}($changed))->toBeFalse()
        ->and($validator->{$method}($valid."\n"))->toBeFalse();
})->with([
    ['isValidInn10', '7707083893', '7707083894'],
    ['isValidInn12', '500100732259', '500100732269'],
    ['isValidInn12', '500100732259', '500100732250'],
    ['isValidOgrn', '1027700132195', '1027700132196'],
    ['isValidOgrnip', '304500116000157', '304500116000158'],
]);

it('checks treasury EKS and paired accounts for each TOFK code', function (string $bik, string $eks): void {
    $validator = new RussianRequisitesValidator;
    $treasury = RussianAccountKind::TreasuryAccount;
    $personal = RussianAccountKind::PersonalTreasury;
    $number = '03100643000000018500';
    $sample0321 = '03211643000000018500';
    $changedEks = substr($eks, 0, -1).'1';
    $changedBik = substr_replace($bik, '9', 4, 1);

    expect($validator->isValidAccount(RussianAccountKind::TreasuryEks, $bik, $eks))->toBeTrue()
        ->and($validator->isValidAccount(RussianAccountKind::TreasuryEks, $bik, $changedEks))->toBeFalse()
        ->and($validator->isValidAccount(RussianAccountKind::TreasuryEks, $changedBik, $eks))->toBeFalse()
        ->and($validator->isValidAccount($treasury, $bik, $number, eksAccountNumber: $eks))->toBeTrue()
        ->and($validator->isValidAccount($treasury, $bik, $sample0321, eksAccountNumber: $eks))->toBeTrue()
        ->and($validator->isValidAccount($treasury, $bik, $number))->toBeFalse()
        ->and($validator->isValidAccount($treasury, $bik, $number, eksAccountNumber: $changedEks))->toBeFalse()
        ->and($validator->isValidAccount($personal, $bik, $number, eksAccountNumber: $eks, treasuryPersonalAccount: '20736U12345'))->toBeTrue()
        ->and($validator->isValidAccount($personal, $bik, $number, eksAccountNumber: $eks))->toBeFalse();

    foreach (['20736U1234', str_repeat('1', 21)] as $invalid) {
        expect($validator->isValidAccount($personal, $bik, $number, eksAccountNumber: $eks, treasuryPersonalAccount: $invalid))->toBeFalse();
    }
    foreach (['03999', '03217', '03241'] as $prefix) {
        expect($validator->isValidAccount($treasury, $bik, $prefix.substr($number, 5), eksAccountNumber: $eks))->toBeFalse();
    }
})->with([
    'Tula' => ['017003983', '40102810445370000059'],
    'Moscow' => ['004525988', '40102810545370000003'],
]);

it('checks bank and correspondent control keys and confines the BIK to its account kind', function (): void {
    $validator = new RussianRequisitesValidator;
    $bank = RussianAccountKind::BankSettlement;
    $number = '40702810538000123456';
    $corr = '30101810400000000225';
    expect($validator->isValidAccount($bank, '044525225', $number, $corr))->toBeTrue()
        ->and($validator->isValidAccount($bank, '044525225', $number))->toBeTrue()
        ->and($validator->isValidAccount($bank, '044525225', '40702810538000123457', $corr))->toBeFalse()
        ->and($validator->isValidAccount($bank, '044525226', $number, $corr))->toBeFalse()
        ->and($validator->isValidAccount($bank, '044525225', $number, '30101810400000000226'))->toBeFalse()
        ->and($validator->isValidAccount($bank, '017003983', $number, $corr))->toBeFalse()
        ->and($validator->isValidAccount($bank, '004525988', $number, $corr))->toBeFalse()
        ->and($validator->isValidAccount(RussianAccountKind::TreasuryAccount, '044525225',
            '03100643000000018500', eksAccountNumber: '40102810445370000059'))->toBeFalse();
});

it('checks the exact structure of format-only identifiers', function (): void {
    $validator = new RussianRequisitesValidator;
    expect($validator->isValidKpp('7707A1389'))->toBeTrue()
        ->and($validator->isValidKpp('7707a1389'))->toBeFalse()
        ->and($validator->isValidKpp('7707389'))->toBeFalse()
        ->and($validator->isValidKbk(str_repeat('0', 20)))->toBeTrue()
        ->and($validator->isValidKbk(str_repeat('0', 19)))->toBeFalse()
        ->and($validator->isValidOktmo('70000000'))->toBeTrue()
        ->and($validator->isValidOktmo('70000000000'))->toBeTrue()
        ->and($validator->isValidOktmo('700000000'))->toBeFalse()
        ->and($validator->isValidIkz(str_repeat('0', 36)))->toBeTrue()
        ->and($validator->isValidIkz(str_repeat('0', 35)))->toBeFalse();
});

it('requires the correct requisites for each kind and a license for the education VAT exemption', function (LegalEntityKind $kind): void {
    $owner = match ($kind) {
        LegalEntityKind::Individual => LegalEntityOwnerType::Parent,
        LegalEntityKind::Ip, LegalEntityKind::SelfEmployedNpd => LegalEntityOwnerType::Tutor,
        LegalEntityKind::MinistryGbs => LegalEntityOwnerType::Ministry,
        default => LegalEntityOwnerType::School,
    };
    $bank = ['account_kind' => 'bank_settlement', 'bik' => '044525225', 'account_number' => '40702810538000123456'];
    $fields = ['legal_name' => 'Example', 'contact_email' => 'finance@example.com'] + match ($kind) {
        LegalEntityKind::Individual => [],
        LegalEntityKind::SelfEmployedNpd => ['inn' => '500100732259'],
        LegalEntityKind::Ip => ['inn' => '500100732259', 'ogrn' => '304500116000157'] + $bank,
        LegalEntityKind::LlcPrivate, LegalEntityKind::NonprofitEdu => [
            'inn' => '7707083893', 'ogrn' => '1027700132195', 'kpp' => '770701001',
            'legal_address' => 'Example address', 'corr_account_number' => '30101810400000000225',
        ] + $bank,
        LegalEntityKind::StateBudgetInstitution, LegalEntityKind::MinistryGbs => [
            'inn' => '7707083893', 'kpp' => '770701001', 'account_kind' => 'treasury_account', 'bik' => '017003983',
            'account_number' => '03100643000000018500', 'eks_account_number' => '40102810445370000059',
            'treasury_personal_account' => '20736U12345', 'oktmo' => '70000000',
        ],
    };

    $validator = new RussianRequisitesValidator;
    $validator->validate($kind, $owner, TaxRegime::Osno, $fields);
    foreach (array_keys($fields) as $required) {
        $missing = $fields;
        unset($missing[$required]);
        expect(fn () => $validator->validate($kind, $owner, TaxRegime::Osno, $missing))->toThrow(InvalidRequisitesException::class);
    }
    expect(fn () => $validator->validate($kind, $owner, TaxRegime::VatExemptEdu149, $fields + ['edu_license_number' => ' ']))
        ->toThrow(InvalidRequisitesException::class, 'edu_license_number');
    $validator->validate($kind, $owner, TaxRegime::VatExemptEdu149, $fields + ['edu_license_number' => 'LICENSE-1']);
})->with(LegalEntityKind::cases());

it('maps stable Billium snapshot keys and detects missing requiredFields', function (): void {
    $entity = new LegalEntity(['legal_name' => 'Example', 'inn' => '7707083893', 'tax_regime' => 'osno']);
    $profile = new BillingProfile(['contact_email' => 'finance@example.com']);
    $profile->setRelation('legalEntity', $entity);
    $profile->assertSatisfiesRequiredFields(['buyer.legalName', 'seller.taxId', 'tax_regime', 'contact_email']);
    expect($profile->toBilliumBuyerSnapshot())->toMatchArray(['legalName' => 'Example', 'taxId' => '7707083893'])
        ->and($profile->toBilliumSellerSnapshot())->toMatchArray(['taxRegime' => 'osno', 'email' => 'finance@example.com'])
        ->and(fn () => $profile->assertSatisfiesRequiredFields(['buyer.bik']))->toThrow(InvalidRequisitesException::class);
});

it('allows a draft-only upsert to create a profile or edit an existing draft', function (?LegalEntityStatus $status, bool $allowed): void {
    expect(UpsertBillingProfile::allowsDraftUpsert($status))->toBe($allowed);
})->with([
    'no active profile' => [null, true],
    'draft' => [LegalEntityStatus::Draft, true],
    'verified' => [LegalEntityStatus::Verified, false],
    'suspended' => [LegalEntityStatus::Suspended, false],
    'active individual' => [LegalEntityStatus::ActiveIndividual, false],
    'archived' => [LegalEntityStatus::Archived, false],
]);
