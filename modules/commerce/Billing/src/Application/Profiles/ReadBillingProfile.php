<?php

declare(strict_types=1);

namespace Billing\Application\Profiles;

use Billing\Domain\Enums\LegalEntityOwnerType;
use Billing\Domain\Models\BillingProfile;
use Billing\Domain\Models\LegalEntity;
use Illuminate\Support\Facades\DB;

final class ReadBillingProfile
{
    public function execute(LegalEntityOwnerType $type, string $id): ?BillingProfile
    {
        return DB::transaction(function () use ($type, $id): ?BillingProfile {
            // Share the entity lock with other reads and exclude concurrent updates/archival.
            $entity = LegalEntity::activeOwner($type, $id)->sharedLock()->first();

            return $entity?->activeProfile()->first()?->setRelation('legalEntity', $entity);
        });
    }
}
