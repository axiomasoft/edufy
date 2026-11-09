<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Gate;

use Billing\Contracts\CreditAccountResolver;
use Billing\Contracts\CreditGateSubject;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Support\Facades\DB;

final readonly class CreditAccountResolverImpl implements CreditAccountResolver
{
    /** @var list<string> */
    private const SCHOOL_HOLDER_TYPES = ['org_schools', 'SchoolOrg\\Domain\\Models\\School'];

    /** @var list<string> */
    private const USER_HOLDER_TYPES = ['users', 'Identity\\Domain\\Models\\User'];

    public function resolve(CreditGateSubject $subject): ?string
    {
        if ($subject->schoolId !== null) {
            return $this->accountId(holderTypes: self::SCHOOL_HOLDER_TYPES, holderId: $subject->schoolId);
        }

        if ($subject->userId !== null) {
            return $this->accountId(holderTypes: self::USER_HOLDER_TYPES, holderId: $subject->userId);
        }

        return null;
    }

    /** @param list<string> $holderTypes */
    private function accountId(array $holderTypes, string $holderId): ?string
    {
        OwnerAdmission::require('commerce.infrastructure.gate.creditaccountresolverimpl.accountId');
        $accountId = DB::table('bil_credit_accounts')
            ->whereIn('holder_type', $holderTypes)
            ->where('holder_id', $holderId)
            ->value('id');

        return is_string($accountId) ? $accountId : null;
    }
}
