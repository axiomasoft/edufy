<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use DomainException;
use Marketplace\Application\Ports\Identity\AccountReader;
use Marketplace\Application\Ports\Identity\CanonicalAccountResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Marketplace\Contracts\RecordAuthorPayout as RecordAuthorPayoutContract;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class RecordAuthorPayout implements RecordAuthorPayoutContract
{
    public function __construct(
        private TenantContext $tenant,
        private AccountReader|false|null $accounts = null,
        private CanonicalAccountResolver|false|null $canonical = null,
        private AuthorLedger|false|null $ledger = null,
        private AuditPort|false|null $audit = null,
    ) {}

    /** @param array<string, mixed> $reference */
    public function recordConfirmed(
        string $actorId,
        string $authorId,
        string $referenceKey,
        array $reference,
        string $currency,
        string $amount,
    ): string {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.recordauthorpayout.recordConfirmed');
        if (! $this->tenant->isPlatform() || ! \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->accounts, \Marketplace\Application\Ports\Identity\AccountReader::class)->isPlatformAdministrator(userId: $actorId)) {
            throw new AuthorizationException('Only a trusted platform finance actor may record a payout.');
        }

        return DB::transaction(function () use ($actorId, $authorId, $referenceKey, $reference, $currency, $amount): string {
            $subjects = array_values(array_unique([$actorId, $authorId]));
            sort($subjects);
            foreach ($subjects as $subjectId) {
                \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->canonical, \Marketplace\Application\Ports\Identity\CanonicalAccountResolver::class)->assertWritable(userId: $subjectId);
            }
            if (\Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->canonical, \Marketplace\Application\Ports\Identity\CanonicalAccountResolver::class)->effectiveId(userId: $authorId) !== $authorId) {
                throw new DomainException('Payout receiver must be a canonical account.');
            }

            // AuthorLedger owns the author+currency serialization lock. Taking a
            // profile row lock first would invert that order against sale/refund
            // inserts, whose FK check runs after the ledger lock.
            $profile = MktAuthorProfile::query()->where('user_id', $authorId)->firstOrFail();
            $outcome = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->ledger, \Marketplace\Domain\Market\Services\AuthorLedger::class)->recordPayout(
                authorProfileId: $profile->id,
                currency: $currency,
                amount: $amount,
                referenceKey: $referenceKey,
                reference: $reference,
            );
            $entry = $outcome['entry'];
            if ($outcome['created']) {
                \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(
                    action: 'marketplace.author_payout.recorded',
                    actorId: $actorId,
                    actorRole: 'platform_admin',
                    panel: 'admin',
                    objectType: 'mkt_author_ledger',
                    objectId: $entry->id,
                    scopeType: 'platform',
                    payload: [
                        'author_id' => $authorId,
                        'author_profile_id' => $profile->id,
                        'reference_key' => $referenceKey,
                        'currency' => $currency,
                        'amount' => $amount,
                    ],
                ));
            }

            return $entry->id;
        }, attempts: 3);
    }
}
