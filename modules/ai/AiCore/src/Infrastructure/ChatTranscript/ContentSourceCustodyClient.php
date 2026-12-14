<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ChatTranscript;

use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Context\ContextAccess;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AiCore\Application\ChatTranscript\TranscriptAuthority;
use AiCore\Contracts\ChatTranscript\AsyncSourceCustodyPort;
use AiCore\Contracts\ChatTranscript\SourceCustodyDecision;
use AiCore\Contracts\MaterialPassageReader;
use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use AiCore\Infrastructure\AgenTools\ContentPassageAccess;
use AiCore\Infrastructure\AgenTools\ContentPassageBlock;
use AiCore\Infrastructure\Journey\DatabaseTextJourneyRecovery;
use AiCore\Infrastructure\Journey\DatabaseTextPilotAdmission;
use Closure;
use DomainException;
use Edufy\Wire\Client\CallContext;

final readonly class ContentSourceCustodyClient implements AsyncSourceCustodyPort, ObservationSourceCustodyPort
{
    public function __construct(private DatabaseTextJourneyRecovery $journal, private ContentPassageBlock $mapper,
        private CanonicalHasher $hasher) {}

    /** @param array<string,mixed> $p
     * @return array{string,Closure():void}
     */
    public function passage(string $school, string $session, string $learner, array $p): array
    {
        $context = app(ExecutionContext::class);
        if ($context->session->value !== $session || $context->identity->tenant->value !== $school
            || $context->identity->actorRef->value !== $learner || $context->identity->consentRef?->value !== $p['consent_ref']) {
            throw new DomainException('TEXT_ACTOR_MISMATCH');
        }
        $reader = app()->make(MaterialPassageReader::class, ['context' => app(CallContext::class)]);
        $read = $reader->read($learner, $p['class_id'], $p['topic_id'], $p['entry_id'], $p['section_index'], $p['material_revision']);
        $expires = now('UTC')->addMinutes(5);
        $block = $this->mapper->from($read, $context, $p['class_id'], new UtcInstant($expires->format('Y-m-d\TH:i:s.u\Z')));
        if ($block === null || $read->passage['section_hash'] !== $p['material_digest']) {
            throw new DomainException('TEXT_MATERIAL_UNAVAILABLE');
        }
        $access = new ContentPassageAccess(app(ContextAccess::class), $reader, $read, $p['class_id'], $this->mapper, $this->hasher);
        $check = function () use ($access, $context, $block, $expires, $school, $session, $p): void {
            if ($expires->isPast() || ! $access->permits($context, $block)
                || $this->watermark($school, $session, $p['entry_id']) >= $p['material_revision']) {
                throw new DomainException('TEXT_MATERIAL_REVOKED');
            }
        };

        return [$read->passage['text'], $check];
    }

    /** @return array<string,mixed>|null */
    private function admittedProfile(string $school, string $session, string $viewer): ?array
    {
        try {
            return app(DatabaseTextPilotAdmission::class)->current($school, $session, $viewer);
        } catch (DomainException $error) {
            if (! in_array($error->getMessage(), ['TEXT_PILOT_GENERATION_FENCED', 'TEXT_DEPLOYMENT_NOT_ADMITTED'], true)) {
                throw $error;
            }

            return null;
        }
    }

    /** @param array<string,mixed> $profile */
    private function materialAvailable(string $school, string $session, string $viewer, array $profile): bool
    {
        try {
            [, $check] = $this->passage($school, $session, $viewer, $profile);
            $check();

            return true;
        } catch (DomainException $error) {
            if (! in_array($error->getMessage(), ['TEXT_MATERIAL_UNAVAILABLE', 'TEXT_MATERIAL_REVOKED'], true)) {
                throw $error;
            }

            return false;
        }
    }

    private function watermark(string $school, string $session, string $source): int
    {
        return $this->journal->latest($school, ['withdrawn', $session, $source])['watermark'] ?? 0;
    }

    public function registerLineageBeforeEncryption(string $schoolId, string $sessionId, string $payloadId,
        string $sourceRef, int $sourceRevision, string $purpose, string $classification): SourceCustodyDecision
    {
        $watermark = $this->watermark($schoolId, $sessionId, $sourceRef);
        $key = ['lineage', $sessionId, $payloadId];
        $lineage = compact('sourceRef', 'sourceRevision', 'purpose', 'classification');
        $prior = $this->journal->latest($schoolId, $key);
        $allowed = $sourceRevision > $watermark && $purpose !== '' && $classification !== ''
            && ($prior === null || array_intersect_key($prior, $lineage) === $lineage);
        if ($allowed && $prior === null) {
            $this->journal->append($schoolId, $key, $lineage);
        }

        return new SourceCustodyDecision($allowed, $sourceRef, $sourceRevision, max($sourceRevision, $watermark),
            ! $allowed, $payloadId, ! $allowed, $allowed ? null : 'custody.stale_source_revision_before_encrypt',
            ['committed_before_encrypt' => $allowed]);
    }

    public function verifyDereferenceCustody(string $schoolId, string $sessionId, string $payloadId,
        string $viewerAccountId, string $purpose): SourceCustodyDecision
    {
        $row = $this->journal->latest($schoolId, ['lineage', $sessionId, $payloadId]);
        $source = $row['sourceRef'] ?? '';
        $revision = $row['sourceRevision'] ?? 0;
        $mark = $this->watermark($schoolId, $sessionId, $source);
        $allowed = $revision > $mark && $row['purpose'] === $purpose;
        if ($allowed) {
            $p = $this->admittedProfile($schoolId, $sessionId, $viewerAccountId);
            $allowed = $p !== null && $source === $p['entry_id'] && $revision === $p['material_revision']
                && $this->materialAvailable($schoolId, $sessionId, $viewerAccountId, $p);
        }

        return new SourceCustodyDecision($allowed, $source, $revision, $mark, ! $allowed, $payloadId, ! $allowed,
            $allowed ? null : 'custody.source_invalidated_or_tombstoned');
    }

    public function invalidateSource(string $schoolId, string $sessionId, string $sourceRef, int $watermark,
        string $reason): SourceCustodyDecision
    {
        $key = ['withdrawn', $sessionId, $sourceRef];
        $prior = $this->journal->latest($schoolId, $key);
        if ($watermark > ($prior['watermark'] ?? 0)) {
            $this->journal->append($schoolId, $key, compact('watermark', 'reason'), ($prior['sequence'] ?? 0) + 1);
        }

        return new SourceCustodyDecision(false, $sourceRef, 0, max($prior['watermark'] ?? 0, $watermark),
            true, redacted: true, reason: $reason);
    }

    public function inspectSourceState(string $sourceKind, string $sourceId, ?string $viewerId = null): array
    {
        $school = $this->journal->school();
        $session = app(ExecutionContext::class)->session->value;
        $status = 'not_found';
        $revision = '';
        if ($viewerId !== null) {
            $p = $this->admittedProfile($school, $session, $viewerId);
            if ($p === null) {
                $status = $sourceKind === 'material' ? 'material_withdrawn' : 'not_found';
            } elseif ($sourceKind === 'message') {
                $facts = app(TranscriptAuthority::class)->current($p['channel_ref'], $viewerId, 'chatom.display', null);
                $row = $this->journal->latest($school, ['inbox', $p['channel_ref'], $sourceId]);
                if ($row !== null && $row['actorId'] === $viewerId && $row['session'] === $session
                    && $facts['session_ref'] === $session && $facts['consent_ref'] === $p['consent_ref']) {
                    $revision = (string) $row['sourceWatermark'];
                    $status = $this->watermark($school, $session, $sourceId) >= $row['sourceWatermark']
                        ? 'globally_deleted' : 'available';
                }
            } elseif ($sourceKind === 'material' && $p['entry_id'] === $sourceId) {
                $revision = (string) $p['material_revision'];
                $available = $this->watermark($school, $session, $sourceId) < $p['material_revision']
                    && $this->materialAvailable($school, $session, $viewerId, $p);
                $status = $available ? 'available' : 'material_withdrawn';
            }
        }

        return ['status' => $status, 'source_id' => $sourceId, 'source_kind' => $sourceKind === 'message' ? 'message' : 'material',
            'source_content_revision' => $revision, 'observed_at' => now()->toISOString(), 'superseded_by_revision' => null];
    }
}
