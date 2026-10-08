<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use DomainException;
use Identity\Contracts\AccountReader;
use Identity\Contracts\CanonicalAccountResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Marketplace\Contracts\RecordAuthorPayout as RecordAuthorPayoutContract;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\TenantContext;

final readonly class RecordAuthorPayout implements RecordAuthorPayoutContract
{
    public function __construct(
        private TenantContext $tenant,
        private AccountReader $accounts,
        private CanonicalAccountResolver $canonical,
        private AuthorLedger $ledger,
        private AuditPort $audit,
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
        if (! $this->tenant->isPlatform() || ! $this->accounts->isPlatformAdministrator(userId: $actorId)) {
            throw new AuthorizationException('Only a trusted platform finance actor may record a payout.');
        }

        return DB::transaction(function () use ($actorId, $authorId, $referenceKey, $reference, $currency, $amount): string {
            $subjects = array_values(array_unique([$actorId, $authorId]));
            sort($subjects);
            foreach ($subjects as $subjectId) {
                $this->canonical->assertWritable(userId: $subjectId);
            }
            if ($this->canonical->effectiveId(userId: $authorId) !== $authorId) {
                throw new DomainException('Payout receiver must be a canonical account.');
            }

            // AuthorLedger owns the author+currency serialization lock. Taking a
            // profile row lock first would invert that order against sale/refund
            // inserts, whose FK check runs after the ledger lock.
            $profile = MktAuthorProfile::query()->where('user_id', $authorId)->firstOrFail();
            $outcome = $this->ledger->recordPayout(
                authorProfileId: $profile->id,
                currency: $currency,
                amount: $amount,
                referenceKey: $referenceKey,
                reference: $reference,
            );
            $entry = $outcome['entry'];
            if ($outcome['created']) {
                $this->audit->write(new AuditRecord(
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
