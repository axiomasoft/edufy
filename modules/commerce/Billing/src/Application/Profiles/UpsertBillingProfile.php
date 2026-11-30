<?php

declare(strict_types=1);

namespace Billing\Application\Profiles;

use Billing\Domain\Enums\LegalEntityKind;
use Billing\Domain\Enums\LegalEntityOwnerType;
use Billing\Domain\Enums\LegalEntityStatus;
use Billing\Domain\Enums\TaxRegime;
use Billing\Domain\Exceptions\BillingProfileConflictException;
use Billing\Domain\Exceptions\InvalidRequisitesException;
use Billing\Domain\Models\BillingProfile;
use Billing\Domain\Models\LegalEntity;
use Billing\Domain\Services\RussianRequisitesValidator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final readonly class UpsertBillingProfile
{
    public function __construct(private RussianRequisitesValidator $validator) {}

    public static function allowsDraftUpsert(?LegalEntityStatus $status): bool
    {
        return $status === null || $status === LegalEntityStatus::Draft;
    }

    /** @param array<string, mixed> $fields */
    public function execute(
        LegalEntityOwnerType $type,
        string $id,
        string $actor,
        ?int $expectedVersion,
        array $fields,
        bool $selfService,
        bool $draftOnly = false,
    ): BillingProfile {
        try {
            return DB::transaction(function () use ($type, $id, $actor, $expectedVersion, $fields, $selfService, $draftOnly): BillingProfile {
                // Serialize upserts for this owner even when no active row exists to lock.
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["billing-profile:{$type->value}:".strtolower($id)]);
                $entity = LegalEntity::activeOwner($type, $id)->lockForUpdate()->first();
                if ($draftOnly && ! self::allowsDraftUpsert($entity?->status)) {
                    throw new AuthorizationException;
                }
                if ($expectedVersion !== $entity?->version) {
                    throw new BillingProfileConflictException('billing.profile_version_conflict');
                }

                $creating = $entity === null;
                $entity ??= new LegalEntity;
                $profile = $creating ? new BillingProfile : $entity->activeProfile()->firstOrFail();
                $wasIndividual = $entity->entity_kind === LegalEntityKind::Individual;
                if ($selfService && ! $creating && ! $wasIndividual) {
                    throw new AuthorizationException;
                }

                $entity->fill($fields);
                $profile->fill($fields);
                $profile->setRelation('legalEntity', $entity);
                $kind = $entity->entity_kind;
                $taxRegime = $entity->tax_regime;
                if ($kind === null || $taxRegime === null || ($selfService && $kind !== LegalEntityKind::Individual)) {
                    throw new InvalidRequisitesException('entity_kind');
                }
                if (! $creating && $wasIndividual !== ($kind === LegalEntityKind::Individual)) {
                    throw new BillingProfileConflictException('billing.profile_invalid_transition');
                }
                $this->validator->validate($kind, $type, $taxRegime, $profile->requisites());

                $status = $entity->status ?? LegalEntityStatus::Draft;
                if ($kind === LegalEntityKind::Individual) {
                    $status = LegalEntityStatus::ActiveIndividual;
                } elseif ($status === LegalEntityStatus::Verified && (
                    $entity->isDirty(array_diff(LegalEntity::REQUISITES, ['short_name', 'postal_address']))
                    || $profile->isDirty(['account_kind', 'bank_name', 'bik', 'account_number', 'corr_account_number',
                        'eks_account_number', 'treasury_personal_account', 'kbk', 'oktmo', 'ikz'])
                    || $entity->verified_by === $actor
                )) {
                    $status = LegalEntityStatus::Draft;
                }

                $maxVersion = (int) (LegalEntity::query()
                    ->where('owner_type', $type->value)->where('owner_id', $id)->max('version') ?? 0);
                $version = max((int) ($entity->version ?? 0), $maxVersion) + 1;
                $entity->forceFill([
                    'owner_type' => $type, 'owner_id' => $id, 'status' => $status, 'version' => $version, 'updated_by' => $actor,
                ]);
                if ($creating) {
                    $entity->created_by = $actor;
                }
                if (! in_array($status, [LegalEntityStatus::Verified, LegalEntityStatus::Suspended], true) || $entity->verified_by === $actor) {
                    $entity->verified_by = null;
                    $entity->verified_at = null;
                }

                $entity->save();
                $profile->forceFill([
                    'legal_entity_id' => $entity->id, 'billium_account_ref' => "acct:{$type->value}:{$id}", 'version' => $version,
                ])->save();

                return $profile->refresh()->setRelation('legalEntity', $entity);
            });
        } catch (UniqueConstraintViolationException $error) {
            if (! str_contains($error->getMessage(), 'bil_legal_entities_active_owner_uniq')
                && ! str_contains($error->getMessage(), 'bil_billing_profiles_active_account_ref_uniq')) {
                throw $error;
            }

            throw new BillingProfileConflictException('billing.profile_version_conflict', previous: $error);
        }
    }
}
