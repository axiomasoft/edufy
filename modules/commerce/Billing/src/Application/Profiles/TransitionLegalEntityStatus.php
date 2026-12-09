<?php

declare(strict_types=1);

namespace Billing\Application\Profiles;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Enums\LegalEntityKind;
use Billing\Domain\Enums\LegalEntityOwnerType;
use Billing\Domain\Enums\LegalEntityStatus;
use Billing\Domain\Enums\PaymentStatus;
use Billing\Domain\Enums\TaxRegime;
use Billing\Domain\Exceptions\BillingProfileConflictException;
use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Models\BillingProfile;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\LegalEntity;
use Billing\Domain\Models\Payment;
use Billing\Domain\Services\RussianRequisitesValidator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class TransitionLegalEntityStatus
{
    public function __construct(private RussianRequisitesValidator $validator) {}

    public function execute(LegalEntityOwnerType $type, string $id, string $actor, ?int $expectedVersion, LegalEntityStatus $target): BillingProfile
    {
        return DB::transaction(function () use ($type, $id, $actor, $expectedVersion, $target): BillingProfile {
            $entity = LegalEntity::activeOwner($type, $id)->lockForUpdate()->firstOrFail();
            if ($expectedVersion !== $entity->version) {
                throw new BillingProfileConflictException('billing.profile_version_conflict');
            }
            $profile = $entity->activeProfile()->firstOrFail()->setRelation('legalEntity', $entity);

            match ($target) {
                LegalEntityStatus::Verified => $this->verify($entity, $profile, $actor),
                LegalEntityStatus::Suspended => $this->suspend($entity),
                LegalEntityStatus::Archived => $this->archive($entity, $profile),
                default => throw new BillingProfileConflictException('billing.profile_invalid_transition'),
            };

            $version = $entity->version + 1;
            $entity->forceFill(['status' => $target, 'version' => $version])->save();
            $profile->forceFill(['version' => $version])->save();

            return $profile;
        });
    }

    private function verify(LegalEntity $entity, BillingProfile $profile, string $actor): void
    {
        if (! in_array($entity->status, [LegalEntityStatus::Draft, LegalEntityStatus::Suspended], true)
            || $entity->entity_kind === LegalEntityKind::Individual) {
            throw new BillingProfileConflictException('billing.profile_invalid_transition');
        }
        if ($actor === $entity->created_by || $actor === $entity->updated_by
            || ($entity->owner_type->isPerson() && $actor === $entity->owner_id)) {
            throw new AuthorizationException;
        }

        $this->validator->validate($entity->entity_kind, $entity->owner_type, $entity->tax_regime, $profile->requisites());
        $requiredFields = match ($entity->entity_kind) {
            LegalEntityKind::StateBudgetInstitution, LegalEntityKind::MinistryGbs => [
                'legalName', 'taxId', 'kpp', 'legalAddress', 'bik', 'bankName', 'accountNumber', 'eksAccountNumber',
                'treasuryPersonalAccount', 'oktmo', 'taxRegime', 'signatoryName', 'signatoryTitle', 'signatoryBasis',
            ],
            LegalEntityKind::LlcPrivate, LegalEntityKind::NonprofitEdu => [
                'legalName', 'taxId', 'kpp', 'ogrn', 'legalAddress', 'bik', 'bankName', 'accountNumber',
                'corrAccount', 'taxRegime', 'signatoryName', 'signatoryTitle', 'signatoryBasis',
            ],
            LegalEntityKind::Ip => [
                'legalName', 'taxId', 'ogrn', 'legalAddress', 'bik', 'bankName', 'accountNumber', 'corrAccount', 'taxRegime',
            ],
            LegalEntityKind::SelfEmployedNpd => ['legalName', 'taxId', 'taxRegime', 'email'],
            LegalEntityKind::Individual => ['legalName', 'email'],
        };
        if ($entity->tax_regime === TaxRegime::VatExemptEdu149) {
            $requiredFields = [...$requiredFields, 'eduLicenseNumber', 'eduLicenseIssuedAt'];
        }
        $profile->assertSatisfiesRequiredFields($requiredFields);
        $entity->forceFill(['verified_by' => $actor, 'verified_at' => now()]);
    }

    private function suspend(LegalEntity $entity): void
    {
        if ($entity->status !== LegalEntityStatus::Verified) {
            throw new BillingProfileConflictException('billing.profile_invalid_transition');
        }
    }

    private function archive(LegalEntity $entity, BillingProfile $profile): void
    {
        $type = match (true) {
            $entity->owner_type === LegalEntityOwnerType::School => LegacyMorphTypes::SCHOOL,
            $entity->owner_type->isPerson() => LegacyMorphTypes::USER,
            default => $entity->owner_type->value,
        };
        if (Invoice::query()->where('customer_type', $type)->where('customer_id', $entity->owner_id)->where('status', InvoiceStatus::Draft->value)->exists()
            || Payment::query()->where('customer_type', $type)->where('customer_id', $entity->owner_id)->where('status', PaymentStatus::Pending->value)->exists()) {
            throw new BillingProfileConflictException('billing.profile_open_obligations');
        }

        $profile->forceFill(['archived_at' => now(), 'is_default' => false]);
    }
}
