<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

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
    private const array SPEND_ACTIONS = ['reserve_usage', 'authorize_dispatch', 'settle_usage', 'record_usage', 'correct_usage'];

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
        $now = new DateTimeImmutable;
        $staleness = (int) config('tariffler.authority.max_staleness_seconds');
        $oldest = $now->modify("-{$staleness} seconds");
        $validUntil = $now->modify("+{$staleness} seconds");
        $outcome = $allowed ? EvidenceOutcome::Allow : EvidenceOutcome::Deny;
        if ($allowed) {
            $db = $this->catalog->connection();
            $head = AuthorityHeads::query($db, $space, $authority, $stream, AuthorityHeadKind::Subject, $subject->key())->first();
            if ($head === null || (int) $head->epoch < $epoch) {
                $operation = 'owner-observation:'.hash('sha256', AuthorityHeads::key(
                    $authority, $stream, AuthorityHeadKind::Subject, $subject->key(),
                )).':'.$revision;
                $this->projection->project($space, $authority, $stream, $subject, $revision, false, $operation);
                $head = AuthorityHeads::query($db, $space, $authority, $stream, AuthorityHeadKind::Subject, $subject->key())->first();
            }
            if (($head->blocked ?? false) || (int) ($head->epoch ?? -1) > $epoch) {
                $outcome = EvidenceOutcome::Deny;
            } elseif (in_array($action, self::SPEND_ACTIONS, true)
                && in_array($kind, AuthorityRevocationConsumer::EVENTS, true)) {
                $observedAt = $db->table('trf_feed_cursors')->useWritePdo()
                    ->where('space_id', $space)->where('feed_key', $kind)->value('observed_at');
                $observed = $observedAt === null ? null : new DateTimeImmutable($observedAt);
                if ($observed === null || $observed <= $oldest || $observed > $now) {
                    $outcome = EvidenceOutcome::Deny;
                } else {
                    $validUntil = $observed->modify("+{$staleness} seconds");
                }
            }
        }

        return new AuthorityEvidence(
            $authority, $stream, $subject, $epoch, $epoch + 1,
            $now, $validUntil, $action, $outcome,
        );
    }
}
