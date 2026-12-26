<?php

declare(strict_types=1);

namespace Billing\Database\Seeders;

use Billing\Domain\Enums\RussianAccountKind;
use Billing\Domain\Models\LegalEntity;
use Billing\Infrastructure\Billium\Documents\DocumentRenderBindingStore;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Documents\Contracts\DocumentProfileRegistry;
use Billium\Documents\Contracts\DocumentSeriesRegistry;
use Billium\Documents\Data\CreateDocumentSeries;
use Billium\Documents\Data\DocumentScope;
use Billium\Documents\Data\RegisterDocumentProfile;
use Billium\Documents\Enums\DocumentType;
use Billium\Documents\Enums\SeriesPeriodPolicy;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\Seeder;

final class BilliumDocumentProfilesSeeder extends Seeder
{
    public function run(CallerContext $callers, DocumentProfileRegistry $profiles, DocumentSeriesRegistry $series): void
    {
        DocumentRenderBindingStore::assertOutsideTransaction();
        $caller = $callers->current();
        $scope = new DocumentScope($caller->sellerRef, $caller->environment);
        $sellerRef = explode(':', $scope->sellerRef);
        $ownerType = $scope->sellerRef === 'seller:edufy_platform' ? 'platform_seller' : ($sellerRef[1] ?? '');
        $ownerId = $sellerRef[2] ?? null;
        $entity = LegalEntity::query()->where('owner_type', $ownerType)->where('status', 'verified')
            ->when($ownerId !== null, static fn ($query) => $query->where('owner_id', $ownerId))->sole();
        $profile = $entity->activeProfile()->firstOrFail();
        $snapshot = $profile->toBilliumSellerSnapshot();
        $snapshot['verifiedVatEvidence'] = config('edufy-billing-host.tax.verified_seller_evidence.'.$scope->sellerRef, []);
        if ($entity->edu_license_number !== null) {
            $snapshot['verifiedEducationLicense'] = $entity->edu_license_number;
        }
        $year = (new DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->format('Y');
        $this->register($profiles, $series, $scope, $snapshot, $entity->version, $year);
    }

    /** @param array<string, mixed> $seller */
    public function register(
        DocumentProfileRegistry $profiles,
        DocumentSeriesRegistry $series,
        DocumentScope $scope,
        array $seller,
        int $sellerRevision,
        string $year,
    ): void {
        $accountKind = $seller['accountKind'] ?? $seller['account_kind'] ?? null;
        $additionalAccountFields = match ($accountKind) {
            RussianAccountKind::TreasuryAccount->value, RussianAccountKind::PersonalTreasury->value => ['eksAccountNumber'],
            RussianAccountKind::TreasuryEks->value => [],
            default => ['corrAccount'],
        };
        $sellerFields = ['legalName', 'taxId', 'legalAddress', 'bankName', 'bik', 'accountNumber', ...$additionalAccountFields];
        $segments = [
            'ru_b2g_ministry' => ['government', $sellerFields, [
                'legalName', 'taxId', 'kpp', 'legalAddress', 'bik', 'eksAccountNumber', 'accountNumber', 'treasuryPersonalAccount', 'oktmo',
            ]],
            'ru_b2b_school' => ['standard', $sellerFields, ['legalName', 'taxId', 'kpp', 'bik', 'accountNumber', 'legalAddress']],
            'ru_b2b_ip_tutor' => ['standard', $sellerFields, ['legalName', 'taxId']],
            'ru_b2c_individual' => ['standard', ['legalName', 'taxId'], ['legalName', 'email']],
        ];
        $types = [DocumentType::Invoice, DocumentType::Act, DocumentType::UniversalTransfer, DocumentType::CreditNote, DocumentType::Correction];
        $prefixes = ['СЧ', 'АКТ', 'УПД', 'КН', 'КОРР'];
        foreach (['government' => '-Г', 'standard' => ''] as $group => $suffix) {
            foreach ($types as $index => $type) {
                $seriesRef = 'ru_'.$group.'_'.$type->value;
                // Billium appends the delimiter and year during allocation.
                $series->createSeries(new CreateDocumentSeries(
                    $scope, $seriesRef, $type, $year, SeriesPeriodPolicy::Yearly, 'Europe/Moscow', $prefixes[$index].$suffix, 6, $sellerRevision,
                ));
                $seriesRefs[$group][$type->value] = $seriesRef;
            }
        }

        foreach ($segments as $name => [$group, $requiredSeller, $requiredBuyer]) {
            $required = [
                ...array_map(static fn (string $field): string => 'seller.'.$field, $requiredSeller),
                ...array_map(static fn (string $field): string => 'buyer.'.$field, $requiredBuyer),
            ];
            $profile = $profiles->register(new RegisterDocumentProfile(
                $scope, $name, $sellerRevision, 'RU', $types,
                ['seriesRef' => $seriesRefs[$group]['invoice'], 'seriesByDocumentType' => $seriesRefs[$group], 'periodPolicy' => 'yearly'],
                'ru_tax_snapshot.v1', ['taxTreatment' => 'original_rate'], $required, 'ru_accounting_primary_402fz', $seller,
            ));
            if (! $profile->isComplete) {
                throw new DomainException('Incomplete document profile '.$name);
            }
        }
    }
}
