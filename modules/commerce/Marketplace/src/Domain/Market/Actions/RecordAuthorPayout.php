<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use DomainException;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Marketplace\Application\Ports\Identity\AccountReader;
use Marketplace\Application\Ports\Identity\CanonicalAccountResolver;
use Marketplace\Contracts\RecordAuthorPayout as RecordAuthorPayoutContract;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Services\AuthorLedger;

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
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.recordauthorpayout.recordConfirmed', 'commerce');
        if (! $this->tenant->isPlatform() || ! RuntimeOwnerAdmission::resolveCollaborator($this->accounts, AccountReader::class)->isPlatformAdministrator(userId: $actorId)) {
            throw new AuthorizationException('Only a trusted platform finance actor may record a payout.');
        }

        // Identity read happens before the transaction (no HTTP under SQL locks); assertWritable re-checks inside.
        if (RuntimeOwnerAdmission::resolveCollaborator($this->canonical, CanonicalAccountResolver::class)->effectiveId(userId: $authorId) !== $authorId) {
            throw new DomainException('Payout receiver must be a canonical account.');
        }

        return DB::transaction(function () use ($actorId, $authorId, $referenceKey, $reference, $currency, $amount): string {
            $subjects = array_values(array_unique([$actorId, $authorId]));
            sort($subjects);
            foreach ($subjects as $subjectId) {
                RuntimeOwnerAdmission::resolveCollaborator($this->canonical, CanonicalAccountResolver::class)->assertWritable(userId: $subjectId);
            }

            // AuthorLedger owns the author+currency serialization lock. Taking a
            // profile row lock first would invert that order against sale/refund
            // inserts, whose FK check runs after the ledger lock.
            $profile = MktAuthorProfile::query()->where('user_id', $authorId)->firstOrFail();
            $outcome = RuntimeOwnerAdmission::resolveCollaborator($this->ledger, AuthorLedger::class)->recordPayout(
                authorProfileId: $profile->id,
                currency: $currency,
                amount: $amount,
                referenceKey: $referenceKey,
                reference: $reference,
            );
            $entry = $outcome['entry'];
            if ($outcome['created']) {
                RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->write(new AuditRecord(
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
