<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Billing\Domain\Enums\SpendAction;
use DateTimeImmutable;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Storage\CatalogStore;

final readonly class EdufyCoverageEvidence
{
    /** @var list<string> */
    private const array SPEND_ACTIONS = [
        SpendAction::ReserveUsage->value,
        SpendAction::AuthorizeDispatch->value,
        SpendAction::SettleUsage->value,
        SpendAction::RecordUsage->value,
        SpendAction::CorrectUsage->value,
    ];

    public function __construct(private CatalogStore $catalog, private AuthorityRevocationConsumer $projection) {}

    public function attest(
        AccessQuery $query,
        string $action,
        string $kind,
        Ref $stream,
        Ref $subject,
        int $revision,
        bool $allowed,
    ): AuthorityEvidence {
        $authority = AuthorityRevocationConsumer::authority($kind);
        $space = $query->space->externalId;
        $epoch = $revision * 2;
        $staleness = (int) config('tariffler.authority.max_staleness_seconds');
        $requiresHeartbeat = $allowed && in_array($action, self::SPEND_ACTIONS, true)
            && in_array($kind, AuthorityRevocationConsumer::EVENTS, true);
        $observedAt = null;
        $outcome = $allowed ? EvidenceOutcome::Allow : EvidenceOutcome::Deny;
        if ($allowed) {
            $db = $this->catalog->connection();
            $headQuery = AuthorityHeads::query($db, $space, $authority, $stream, AuthorityHeadKind::Subject, $subject->key());
            $head = $headQuery->first();
            if ($kind === 'enrollment' && $head !== null && ! $head->blocked && (int) $head->epoch <= $epoch) {
                // A fresh positive answer can reuse an already active head.
                $epoch = (int) $head->epoch;
                $revision = intdiv($epoch, 2);
            }
            if ($head === null || (int) $head->epoch < $epoch) {
                $operation = 'owner-observation:'.hash('sha256', AuthorityHeads::key(
                    $authority, $stream, AuthorityHeadKind::Subject, $subject->key(),
                )).':'.$revision;
                $this->projection->project($space, $authority, $stream, $subject, $revision, false, $operation);
                $head = $headQuery->first();
            }
            if (($head->blocked ?? false) || (int) ($head->epoch ?? -1) > $epoch) {
                $outcome = EvidenceOutcome::Deny;
            } elseif ($requiresHeartbeat) {
                $observedAt = $db->table('trf_feed_cursors')->useWritePdo()
                    ->where('space_id', $space)->where('feed_key', AuthorityRevocationConsumer::KEY)->value('observed_at');
            }
        }

        $now = new DateTimeImmutable;
        $validUntil = $now->modify("+{$staleness} seconds");
        if ($requiresHeartbeat && $outcome === EvidenceOutcome::Allow) {
            $observed = $observedAt === null ? null : new DateTimeImmutable($observedAt);
            $heartbeatExpiry = $observed?->modify("+{$staleness} seconds");
            if ($heartbeatExpiry === null || $heartbeatExpiry <= $now || $observed > $now) {
                $outcome = EvidenceOutcome::Deny;
            } else {
                $validUntil = $heartbeatExpiry;
            }
        }

        return new AuthorityEvidence(
            $authority, $stream, $subject, $epoch, $epoch + 1,
            $now, $validUntil, $action, $outcome,
        );
    }
}
