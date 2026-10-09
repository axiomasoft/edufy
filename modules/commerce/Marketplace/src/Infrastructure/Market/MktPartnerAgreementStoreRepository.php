<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Carbon\CarbonImmutable;
use Marketplace\Domain\Market\Models\MktPartnerAgreement;

final readonly class MktPartnerAgreementStoreRepository
{
    /**
     * @return array{
     *     id: string,
     *     author_profile_id: string,
     *     version: int,
     *     content_hash: string,
     *     body: string,
     *     effective_from: CarbonImmutable,
     *     effective_to: CarbonImmutable|null,
     *     accepted_at: CarbonImmutable|null,
     *     accepted_by: string|null,
     * }
     */
    public function insert(
        string $authorProfileId,
        int $version,
        string $contentHash,
        string $body,
        CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveTo = null,
    ): array {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.market.mktpartneragreementstorerepository.insert');
        $agreement = MktPartnerAgreement::query()->create([
            'author_profile_id' => $authorProfileId,
            'version' => $version,
            'content_hash' => $contentHash,
            'body' => $body,
            'effective_from' => $effectiveFrom,
            'effective_to' => $effectiveTo,
        ]);

        return $this->snapshot(agreement: $agreement);
    }

    public function recordAcceptance(string $agreementId, string $acceptedBy, CarbonImmutable $acceptedAt): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.market.mktpartneragreementstorerepository.recordAcceptance');
        MktPartnerAgreement::query()->whereKey($agreementId)->update([
            'accepted_at' => $acceptedAt,
            'accepted_by' => $acceptedBy,
        ]);
    }

    /**
     * @return array{
     *     id: string,
     *     author_profile_id: string,
     *     version: int,
     *     content_hash: string,
     *     body: string,
     *     effective_from: CarbonImmutable,
     *     effective_to: CarbonImmutable|null,
     *     accepted_at: CarbonImmutable|null,
     *     accepted_by: string|null,
     * }|null
     */
    public function findVersion(string $authorProfileId, int $version): ?array
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.market.mktpartneragreementstorerepository.findVersion');
        $agreement = MktPartnerAgreement::query()
            ->where('author_profile_id', $authorProfileId)
            ->where('version', $version)
            ->first();

        return $agreement === null ? null : $this->snapshot(agreement: $agreement);
    }

    /**
     * @return array{
     *     id: string,
     *     author_profile_id: string,
     *     version: int,
     *     content_hash: string,
     *     body: string,
     *     effective_from: CarbonImmutable,
     *     effective_to: CarbonImmutable|null,
     *     accepted_at: CarbonImmutable|null,
     *     accepted_by: string|null,
     * }
     */
    private function snapshot(MktPartnerAgreement $agreement): array
    {
        return [
            'id' => $agreement->id,
            'author_profile_id' => $agreement->author_profile_id,
            'version' => $agreement->version,
            'content_hash' => $agreement->content_hash,
            'body' => $agreement->body,
            'effective_from' => $agreement->effective_from,
            'effective_to' => $agreement->effective_to,
            'accepted_at' => $agreement->accepted_at,
            'accepted_by' => $agreement->accepted_by,
        ];
    }
}
