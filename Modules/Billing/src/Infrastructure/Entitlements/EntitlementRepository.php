<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Entitlements;

use Billing\Domain\Enums\EntitlementFeature;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Entitlement;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class EntitlementRepository
{
    /** @var list<string> */
    private const SCHOOL_HOLDER_TYPES = ['org_schools', 'SchoolOrg\\Domain\\Models\\School'];

    public function findForAccount(string $accountId, string $featureCode): ?Entitlement
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.entitlements.entitlementrepository.findForAccount');
        return Entitlement::query()
            ->where('account_id', $accountId)
            ->where('feature_code', $featureCode)
            ->first();
    }

    public function accountIdForSchool(string $schoolId): ?string
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.entitlements.entitlementrepository.accountIdForSchool');
        $accountId = DB::table('bil_credit_accounts')
            ->whereIn('holder_type', self::SCHOOL_HOLDER_TYPES)
            ->where('holder_id', $schoolId)
            ->value('id');

        return is_string($accountId) ? $accountId : null;
    }

    public function schoolIdForAccount(CreditAccount $account): ?string
    {
        if (! in_array($account->holder_type, self::SCHOOL_HOLDER_TYPES, true)) {
            return null;
        }

        return $account->holder_id;
    }

    /** @return Collection<int, Entitlement> */
    public function enabledAiCreditsEntitlements(): Collection
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.entitlements.entitlementrepository.enabledAiCreditsEntitlements');
        return Entitlement::query()
            ->where('feature_code', EntitlementFeature::AiCredits->value)
            ->where('enabled', true)
            ->whereNotNull('value')
            ->get();
    }

    /** @return list<string> */
    public function accountIdsWithoutAiCreditsEntitlement(): array
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.entitlements.entitlementrepository.accountIdsWithoutAiCreditsEntitlement');
        return ModelSnapshot::stringList(DB::table('bil_credit_accounts as accounts')
            ->leftJoin('bil_entitlements as entitlements', function (JoinClause $join): void {
                $join->on('entitlements.account_id', '=', 'accounts.id')
                    ->where('entitlements.feature_code', EntitlementFeature::AiCredits->value);
            })
            ->whereNull('entitlements.id')->pluck('accounts.id')
            ->values()
            ->all());
    }

    public function upsert(
        string $accountId,
        string $featureCode,
        bool $enabled,
        ?string $value,
        ?string $resetInterval = null,
    ): Entitlement {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.entitlements.entitlementrepository.upsert');
        $entitlement = Entitlement::query()->updateOrCreate(
            attributes: [
                'account_id' => $accountId,
                'feature_code' => $featureCode,
            ],
            values: [
                'enabled' => $enabled,
                'value' => $value,
                'reset_interval' => $resetInterval,
            ],
        );

        return $entitlement->refresh();
    }
}
