<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Contracts\Corpus\CorpusRetrievalInvalidationPort;
use AiCore\Contracts\Corpus\CorpusRetrievalReceipt;

final class SyntheticP11CorpusWitnesses implements CorpusRetrievalInvalidationPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_AICORE_CORPUS_KNOWKIT_P11_WITNESS';

    /** @var array<string, array{source_id: string, source_revision: int, rights_revision: int, snapshot_id: string, status: string, sections: array<int, array{text: string, approved: bool, answer_key: bool}>}> */
    private array $releases = [];

    /** @var array<string, list<string>> */
    private array $annotatedRunsByRelease = [];

    public function seedRelease(
        string $releaseId,
        string $sourceId,
        int $sourceRevision,
        int $rightsRevision,
        string $snapshotId,
        array $sections,
    ): void {
        $this->releases[$releaseId] = [
            'source_id' => $sourceId,
            'source_revision' => $sourceRevision,
            'rights_revision' => $rightsRevision,
            'snapshot_id' => $snapshotId,
            'status' => 'available',
            'sections' => $sections,
        ];
    }

    public function retrieveGroundedPassage(array $query): CorpusRetrievalReceipt
    {
        $operationId = (string) ($query['operation_id'] ?? '0195AIC0-0000-7000-8000-000000000001');
        $schoolId = (string) $query['school_id'];
        $learnerId = (string) $query['learner_id'];
        $sourceId = (string) $query['source_id'];
        $sourceRevision = (int) $query['source_revision'];
        $rightsRevision = (int) $query['rights_revision'];
        $releaseId = (string) $query['release_id'];
        $snapshotId = (string) ($query['snapshot_id'] ?? '01JSNAPSHOT000000000000001');
        $sectionIndex = (int) $query['section_index'];
        $audienceHash = 'sha-256:'.hash('sha256', $schoolId.':'.$learnerId);

        if (($query['simulate_uncertain_disclosure_commit'] ?? false) === true) {
            return new CorpusRetrievalReceipt(
                operationId: $operationId,
                schoolId: $schoolId,
                learnerId: $learnerId,
                sourceId: $sourceId,
                sourceRevision: $sourceRevision,
                rightsRevision: $rightsRevision,
                releaseId: $releaseId,
                snapshotId: $snapshotId,
                sectionIndex: $sectionIndex,
                outcome: 'unknown',
                passageText: null,
                passageSha256: null,
                audienceHash: $audienceHash,
                invalidatedCaches: [],
                annotatedRunIds: [],
                witnessKind: self::WITNESS_KIND,
            );
        }

        if (! isset($this->releases[$releaseId])) {
            return new CorpusRetrievalReceipt(
                operationId: $operationId,
                schoolId: $schoolId,
                learnerId: $learnerId,
                sourceId: $sourceId,
                sourceRevision: $sourceRevision,
                rightsRevision: $rightsRevision,
                releaseId: $releaseId,
                snapshotId: $snapshotId,
                sectionIndex: $sectionIndex,
                outcome: 'missing',
                passageText: null,
                passageSha256: null,
                audienceHash: $audienceHash,
                invalidatedCaches: [],
                annotatedRunIds: [],
                witnessKind: self::WITNESS_KIND,
            );
        }

        $release = $this->releases[$releaseId];
        if ($release['status'] !== 'available') {
            return new CorpusRetrievalReceipt(
                operationId: $operationId,
                schoolId: $schoolId,
                learnerId: $learnerId,
                sourceId: $sourceId,
                sourceRevision: $sourceRevision,
                rightsRevision: $rightsRevision,
                releaseId: $releaseId,
                snapshotId: $snapshotId,
                sectionIndex: $sectionIndex,
                outcome: $release['status'],
                passageText: null,
                passageSha256: null,
                audienceHash: $audienceHash,
                invalidatedCaches: ['derivatives', 'corpus', 'profile_binding', 'summary', 'index', 'cache'],
                annotatedRunIds: $this->annotatedRunsByRelease[$releaseId] ?? [],
                witnessKind: self::WITNESS_KIND,
            );
        }

        if ($release['source_revision'] !== $sourceRevision || $release['rights_revision'] !== $rightsRevision) {
            return new CorpusRetrievalReceipt(
                operationId: $operationId,
                schoolId: $schoolId,
                learnerId: $learnerId,
                sourceId: $sourceId,
                sourceRevision: $sourceRevision,
                rightsRevision: $rightsRevision,
                releaseId: $releaseId,
                snapshotId: $snapshotId,
                sectionIndex: $sectionIndex,
                outcome: 'stale',
                passageText: null,
                passageSha256: null,
                audienceHash: $audienceHash,
                invalidatedCaches: [],
                annotatedRunIds: [],
                witnessKind: self::WITNESS_KIND,
            );
        }

        $section = $release['sections'][$sectionIndex] ?? null;
        if ($section === null) {
            return new CorpusRetrievalReceipt(
                operationId: $operationId,
                schoolId: $schoolId,
                learnerId: $learnerId,
                sourceId: $sourceId,
                sourceRevision: $sourceRevision,
                rightsRevision: $rightsRevision,
                releaseId: $releaseId,
                snapshotId: $snapshotId,
                sectionIndex: $sectionIndex,
                outcome: 'empty',
                passageText: null,
                passageSha256: null,
                audienceHash: $audienceHash,
                invalidatedCaches: [],
                annotatedRunIds: [],
                witnessKind: self::WITNESS_KIND,
            );
        }

        if ($section['approved'] !== true || $section['answer_key'] === true) {
            return new CorpusRetrievalReceipt(
                operationId: $operationId,
                schoolId: $schoolId,
                learnerId: $learnerId,
                sourceId: $sourceId,
                sourceRevision: $sourceRevision,
                rightsRevision: $rightsRevision,
                releaseId: $releaseId,
                snapshotId: $snapshotId,
                sectionIndex: $sectionIndex,
                outcome: 'unpublished',
                passageText: null,
                passageSha256: null,
                audienceHash: $audienceHash,
                invalidatedCaches: [],
                annotatedRunIds: [],
                witnessKind: self::WITNESS_KIND,
            );
        }

        $text = $section['text'];

        return new CorpusRetrievalReceipt(
            operationId: $operationId,
            schoolId: $schoolId,
            learnerId: $learnerId,
            sourceId: $sourceId,
            sourceRevision: $sourceRevision,
            rightsRevision: $rightsRevision,
            releaseId: $releaseId,
            snapshotId: $snapshotId,
            sectionIndex: $sectionIndex,
            outcome: 'available',
            passageText: $text,
            passageSha256: 'sha-256:'.hash('sha256', $text),
            audienceHash: $audienceHash,
            invalidatedCaches: [],
            annotatedRunIds: [],
            witnessKind: self::WITNESS_KIND,
        );
    }

    public function invalidateDerivativeAndCacheLineage(array $command): CorpusRetrievalReceipt
    {
        $releaseId = (string) $command['release_id'];
        $reason = (string) $command['reason'];
        $runIds = array_values(array_map('strval', (array) ($command['historical_run_ids'] ?? [])));

        if (isset($this->releases[$releaseId])) {
            $this->releases[$releaseId]['status'] = $reason === 'rights_revoked' || $reason === 'session_enrollment_revoked'
                ? 'denied'
                : 'withdrawn';
        }
        $this->annotatedRunsByRelease[$releaseId] = $runIds;

        return new CorpusRetrievalReceipt(
            operationId: (string) ($command['operation_id'] ?? '0195AIC0-0000-7000-8000-000000000999'),
            schoolId: (string) ($command['school_id'] ?? ''),
            learnerId: (string) ($command['learner_id'] ?? ''),
            sourceId: (string) ($command['source_id'] ?? ''),
            sourceRevision: (int) ($command['source_revision'] ?? 1),
            rightsRevision: (int) ($command['rights_revision'] ?? 1),
            releaseId: $releaseId,
            snapshotId: (string) ($command['snapshot_id'] ?? '01JSNAPSHOT000000000000001'),
            sectionIndex: 0,
            outcome: $reason === 'rights_revoked' || $reason === 'session_enrollment_revoked' ? 'denied' : 'withdrawn',
            passageText: null,
            passageSha256: null,
            audienceHash: 'sha-256:'.hash('sha256', 'invalidated'),
            invalidatedCaches: ['derivatives', 'corpus', 'profile_binding', 'summary', 'index', 'cache'],
            annotatedRunIds: $runIds,
            witnessKind: self::WITNESS_KIND,
        );
    }
}
