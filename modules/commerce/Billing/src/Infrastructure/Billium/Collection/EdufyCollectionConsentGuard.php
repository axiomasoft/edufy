<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Collection;

use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billium\Collection\Contracts\CollectionConsentGuard;
use Billium\Collection\Data\CollectionScope;
use Billium\Collection\Data\HostConsentAuthoritySnapshot;
use Billium\Core\Contracts\Runtime\CallerContext;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

final readonly class EdufyCollectionConsentGuard implements CollectionConsentGuard
{
    public function __construct(private EdufyMerchantCredentials $authority, private CallerContext $callers) {}

    public function currentAuthority(CollectionScope $scope, string $billingAccountRef, string $consentRef): HostConsentAuthoritySnapshot
    {
        $caller = $this->callers->current();
        if ($scope->sellerRef !== $caller->sellerRef || $scope->environment !== $caller->environment) {
            throw new DomainException('Foreign consent scope');
        }
        $claims = $this->authority->claims('collection-consent', [$caller->installationRef, $scope, $billingAccountRef, $consentRef]);
        $individual = DB::connection(config('billium.connection'))->table('commerce.bil_billing_profiles as p')
            ->join('commerce.bil_legal_entities as e', 'e.id', '=', 'p.legal_entity_id')
            ->where('p.billium_account_ref', $billingAccountRef)->whereNull('p.archived_at')
            ->whereIn('e.owner_type', ['parent', 'student'])->whereIn('e.status', ['active_individual', 'verified'])->exists();
        $active = $individual && ($claims['active'] ?? false) === true;

        return new HostConsentAuthoritySnapshot($scope->sellerRef, $scope->environment, $billingAccountRef, $consentRef,
            $claims['consentVersion'], $claims['sourceRevision'], $claims['cancellationGeneration'], $active,
            $active ? null : 'manual_collection_required', 'sha256:'.hash('sha256', EdufyMerchantCredentials::json($claims)), new DateTimeImmutable);
    }
}
