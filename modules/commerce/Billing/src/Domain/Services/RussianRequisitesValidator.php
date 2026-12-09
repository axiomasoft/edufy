<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Billing\Domain\Enums\LegalEntityKind;
use Billing\Domain\Enums\LegalEntityOwnerType;
use Billing\Domain\Enums\RussianAccountKind;
use Billing\Domain\Enums\TaxRegime;
use Billing\Domain\Exceptions\InvalidRequisitesException;

final class RussianRequisitesValidator
{
    public function isValidInn10(string $value): bool
    {
        return preg_match('/^[0-9]{10}$/D', $value) === 1
            && $this->innDigit($value, [2, 4, 10, 3, 5, 9, 4, 6, 8]);
    }

    public function isValidInn12(string $value): bool
    {
        return preg_match('/^[0-9]{12}$/D', $value) === 1
            && $this->innDigit($value, [7, 2, 4, 10, 3, 5, 9, 4, 6, 8])
            && $this->innDigit($value, [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8]);
    }

    /** @param list<int> $weights */
    private function innDigit(string $value, array $weights): bool
    {
        $sum = 0;
        foreach ($weights as $index => $weight) {
            $sum += (int) $value[$index] * $weight;
        }

        return ($sum % 11) % 10 === (int) $value[count($weights)];
    }

    public function isValidOgrn(string $value): bool
    {
        return preg_match('/^[0-9]{13}$/D', $value) === 1
            && bcmod(bcmod(substr($value, 0, 12), '11', 0), '10', 0) === $value[12];
    }

    public function isValidOgrnip(string $value): bool
    {
        return preg_match('/^[0-9]{15}$/D', $value) === 1
            && bcmod(bcmod(substr($value, 0, 14), '13', 0), '10', 0) === $value[14];
    }

    public function isValidKpp(string $value): bool
    {
        return preg_match('/^[0-9]{4}[0-9A-Z]{2}[0-9]{3}$/D', $value) === 1;
    }

    public function isValidKbk(string $value): bool
    {
        return preg_match('/^[0-9]{20}$/D', $value) === 1;
    }

    public function isValidOktmo(string $value): bool
    {
        return preg_match('/^(?:[0-9]{8}|[0-9]{11})$/D', $value) === 1;
    }

    public function isValidIkz(string $value): bool
    {
        return preg_match('/^[0-9]{36}$/D', $value) === 1;
    }

    public function cbrChecksumValid(string $prefix3, string $account20): bool
    {
        if (preg_match('/^[0-9]{3}$/D', $prefix3) !== 1 || preg_match('/^[0-9]{20}$/D', $account20) !== 1) {
            return false;
        }

        $weights = [7, 1, 3];
        $sum = 0;
        foreach (str_split($prefix3.$account20) as $index => $digit) {
            $sum += (int) $digit * $weights[$index % 3];
        }

        return $sum % 10 === 0;
    }

    public function isValidAccount(
        RussianAccountKind $kind,
        string $bik,
        string $accountNumber,
        ?string $corrAccount = null,
        ?string $eksAccountNumber = null,
        ?string $treasuryPersonalAccount = null,
    ): bool {
        $prefix = '0'.substr($bik, 4, 2);

        return match ($kind) {
            RussianAccountKind::BankSettlement => preg_match('/^04[0-9]{7}$/D', $bik) === 1
                && $this->cbrChecksumValid(substr($bik, 6, 3), $accountNumber)
                && ($corrAccount === null || (preg_match('/^30101[0-9]{15}$/D', $corrAccount) === 1
                    && $this->cbrChecksumValid($prefix, $corrAccount)))
                && $eksAccountNumber === null && $treasuryPersonalAccount === null,
            RussianAccountKind::TreasuryEks => preg_match('/^(?:01[0-9]{7}|0045[0-9]{5}|04[0-9]{7})$/D', $bik) === 1
                && preg_match('/^40102[0-9]{15}$/D', $accountNumber) === 1
                && $this->cbrChecksumValid($prefix, $accountNumber)
                && $corrAccount === null && $eksAccountNumber === null && $treasuryPersonalAccount === null,
            RussianAccountKind::TreasuryAccount, RussianAccountKind::PersonalTreasury =>
                preg_match('/^(?:01[0-9]{7}|0045[0-9]{5})$/D', $bik) === 1
                && preg_match('/^(?:03100|0321[1-6]|0322[1-6]|0323[1-6]|0326[1-6])[0-9]{15}$/D', $accountNumber) === 1
                && $eksAccountNumber !== null
                && $this->isValidAccount(RussianAccountKind::TreasuryEks, $bik, $eksAccountNumber)
                && $corrAccount === null
                && ($kind === RussianAccountKind::TreasuryAccount && $treasuryPersonalAccount === null
                    || preg_match('/^[0-9A-Za-z]{11,20}$/D', $treasuryPersonalAccount ?? '') === 1),
        };
    }

    /** @param array<string, mixed> $fields Validated wire fields or stored attributes. */
    public function validate(LegalEntityKind $kind, LegalEntityOwnerType $ownerType, TaxRegime $taxRegime, array $fields): void
    {
        $accountKind = isset($fields['account_kind']) ? RussianAccountKind::tryFrom($fields['account_kind']) : null;
        $inn = $fields['inn'] ?? null;
        $ogrn = $fields['ogrn'] ?? null;
        $kpp = $fields['kpp'] ?? null;
        $corr = $fields['corr_account_number'] ?? null;
        $eks = $fields['eks_account_number'] ?? null;
        $personal = $fields['treasury_personal_account'] ?? null;
        $contactEmail = $fields['contact_email'] ?? '';

        $this->require(trim($fields['legal_name'] ?? '') !== '', 'legal_name');
        $this->require(filter_var($contactEmail, FILTER_VALIDATE_EMAIL) !== false, 'contact_email');
        $this->require($taxRegime !== TaxRegime::VatExemptEdu149 || trim($fields['edu_license_number'] ?? '') !== '', 'edu_license_number');
        $this->require($kind !== LegalEntityKind::Individual || $ownerType->allowsIndividual(), 'entity_kind');
        $this->require($ownerType !== LegalEntityOwnerType::Tutor
            || in_array($kind, [LegalEntityKind::Ip, LegalEntityKind::SelfEmployedNpd, LegalEntityKind::LlcPrivate], true), 'entity_kind');

        $government = in_array($kind, [LegalEntityKind::MinistryGbs, LegalEntityKind::StateBudgetInstitution], true);
        $corporate = in_array($kind, [LegalEntityKind::LlcPrivate, LegalEntityKind::NonprofitEdu], true);
        $organization = $government || $corporate;

        $this->require($inn === null ? $kind === LegalEntityKind::Individual : (
            $organization ? $this->isValidInn10($inn) : $this->isValidInn12($inn)
        ), 'inn');
        $this->require($organization ? $this->isValidKpp($kpp ?? '') : $kpp === null, 'kpp');
        $this->require($ogrn === null ? ! $corporate && $kind !== LegalEntityKind::Ip : (
            $kind === LegalEntityKind::Ip ? $this->isValidOgrnip($ogrn) : $organization && $this->isValidOgrn($ogrn)
        ), 'ogrn');

        if ($government) {
            $this->require(in_array($accountKind, [RussianAccountKind::TreasuryAccount, RussianAccountKind::PersonalTreasury], true), 'account_kind');
            $this->require($personal !== null, 'treasury_personal_account');
            $this->require(isset($fields['oktmo']), 'oktmo');
        }
        if ($corporate || $kind === LegalEntityKind::Ip) {
            $this->require($accountKind === RussianAccountKind::BankSettlement, 'account_kind');
        }
        if ($corporate) {
            $this->require($corr !== null, 'corr_account_number');
            $this->require(trim($fields['legal_address'] ?? '') !== '', 'legal_address');
        }

        $bik = $fields['bik'] ?? null;
        $number = $fields['account_number'] ?? null;
        $this->require($accountKind === null
            ? ! isset($fields['account_kind']) && $bik === null && $number === null && $corr === null && $eks === null && $personal === null
            : $this->isValidAccount($accountKind, $bik ?? '', $number ?? '', $corr, $eks, $personal), 'account');
        $this->require(! isset($fields['kbk']) || $this->isValidKbk($fields['kbk']), 'kbk');
        $this->require(! isset($fields['oktmo']) || $this->isValidOktmo($fields['oktmo']), 'oktmo');
        $this->require(! isset($fields['ikz']) || $this->isValidIkz($fields['ikz']), 'ikz');
    }

    private function require(bool $valid, string $field): void
    {
        if (! $valid) {
            throw new InvalidRequisitesException($field);
        }
    }
}
