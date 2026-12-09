<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Erasure;

use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Platform\ErasurePortResult;
use RuntimeException;
use Throwable;

final readonly class ChatomSubjectErasureOrchestrator
{
    public const array REQUIRED_SPACES = ['default', 'forum'];

    public const array ALLOWED_SCOPES = ['default', 'forum', 'all_spaces'];

    private const array EMPTY_COUNTS = ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0];

    public function __construct(
        private PlatformSubjectErasureAuthorizer $authorizer,
        private TenantSpaceErasureDriver $spaceDriver,
        private ErasureReceiptStore $receiptStore,
    ) {}

    public function eraseSubject(string $tenantId, string $requestId, string $subjectUserId, string $scopeKind = 'all_spaces'): ErasurePortResult
    {
        $expectedSpaces = match ($scopeKind) {
            'default', 'forum' => [$scopeKind],
            'all_spaces' => self::REQUIRED_SPACES,
            default => [],
        };
        if ($expectedSpaces === []) {
            return $this->failure('erasure_invalid_scope');
        }

        $requestId = strtolower($requestId);
        $subjectUserId = strtolower($subjectUserId);
        $held = 0;
        $scanned = 0;
        try {
            $decision = $this->authorizer->authorize($requestId, $subjectUserId, $scopeKind);
            if ($decision->held) {
                return $this->failure('legal_hold_active', max(1, count($decision->holds)));
            }
            if (! $decision->authorized || $decision->authorizationId === null) {
                return $this->failure($decision->reason ?? 'subject_erasure_denied');
            }

            $enumeratedSpaceKeys = $this->spaceDriver->listTenantSpaces($tenantId, $scopeKind);
            if (array_diff($expectedSpaces, $enumeratedSpaceKeys) !== []) {
                return $this->failure('erasure_required_spaces_missing');
            }
            if (array_diff($enumeratedSpaceKeys, $expectedSpaces) !== []) {
                return $this->failure('erasure_out_of_scope_spaces');
            }

            $receipt = DB::transaction(function () use ($tenantId, $requestId, $subjectUserId, $scopeKind, $decision, $expectedSpaces, &$held, &$scanned): ?ErasureCompletionReceipt {
                DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['messenger.subject-erasure:'.$requestId]);
                $receipt = $this->receiptStore->find($requestId);
                if ($receipt !== null) {
                    return $receipt->tenantId === $tenantId && $receipt->subjectUserId === $subjectUserId
                        && $receipt->scopeKind === $scopeKind && $receipt->authorizationId === $decision->authorizationId
                        && $receipt->spacesScanned === $expectedSpaces ? $receipt : null;
                }

                if ($decision->expiresAt === null || $decision->expiresAt <= now()) {
                    throw new RuntimeException('Subject erasure authority expired while waiting for the receipt lock.');
                }

                $purged = $tombstones = 0;
                foreach ($expectedSpaces as $space) {
                    $result = $this->spaceDriver->purgeSubjectInSpace($tenantId, $space, $subjectUserId, $decision->authorizationId);
                    $scanned++;
                    $purged += $result['messages_purged'];
                    $tombstones += $result['tombstones_written'];
                    $held += $result['held_messages'];
                }
                if ($held > 0) {
                    throw new RuntimeException('legal_hold_active');
                }

                $receipt = new ErasureCompletionReceipt($tenantId, $requestId, $decision->authorizationId, $subjectUserId,
                    $scopeKind, $expectedSpaces, $purged, $tombstones, now()->toImmutable());
                $this->receiptStore->record($receipt);

                return $receipt;
            });
        } catch (Throwable) {
            return $held > 0 ? $this->failure('legal_hold_active', $held, $scanned) : $this->failure('erasure_execution_failed');
        }

        if ($receipt === null) {
            return $this->failure('erasure_receipt_conflict');
        }

        return new ErasurePortResult(implemented: true, success: true, counts: [
            'spaces_scanned' => count($receipt->spacesScanned),
            'messages_purged' => $receipt->messagesPurged,
            'tombstones_written' => $receipt->tombstonesWritten,
            'held' => 0,
        ]);
    }

    private function failure(string $reason, int $held = 0, int $scanned = 0): ErasurePortResult
    {
        return new ErasurePortResult(implemented: true, success: false, counts: [
            ...self::EMPTY_COUNTS, 'spaces_scanned' => $scanned, 'held' => $held,
        ], failureReason: $reason);
    }
}
