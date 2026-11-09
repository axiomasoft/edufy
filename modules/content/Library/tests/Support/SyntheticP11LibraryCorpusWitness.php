<?php

declare(strict_types=1);

namespace Library\Tests\Support;

use Library\Contracts\CorpusReleasePort;
use Library\Contracts\CorpusReleaseSnapshot;

final class SyntheticP11LibraryCorpusWitness implements CorpusReleasePort
{
    public const string WITNESS_KIND = 'SYNTHETIC_LIBRARY_CORPUS_P11_WITNESS';

    /** @var array<string, CorpusReleaseSnapshot> */
    private array $snapshots = [];

    public function publishReviewedCorpus(array $command): CorpusReleaseSnapshot
    {
        $releaseId = (string) ($command['release_id'] ?? '0195LIB0-0000-7000-8000-000000000001');
        $snapshot = new CorpusReleaseSnapshot(
            releaseId: $releaseId,
            sourceId: (string) $command['source_id'],
            sourceRevision: (int) ($command['source_revision'] ?? 1),
            rightsRevision: (int) ($command['rights_revision'] ?? 1),
            originalVersionId: (string) $command['original_version_id'],
            originalSha256: strtolower((string) $command['original_sha256']),
            chunkSetId: (string) ($command['chunk_set_id'] ?? '01JLIBCHUNKSET000000000001'),
            generationId: (string) ($command['generation_id'] ?? '01JLIBGENERATION0000000001'),
            snapshotId: (string) ($command['snapshot_id'] ?? '01JLIBSNAPSHOT000000000001'),
            status: 'sealed_published',
            fragments: array_values((array) $command['fragments']),
            invalidatedConsumers: [],
            witnessKind: self::WITNESS_KIND,
        );

        $this->snapshots[$releaseId] = $snapshot;

        return $snapshot;
    }

    public function resolveReadableFragment(array $query): ?array
    {
        $releaseId = (string) ($query['release_id'] ?? '');
        $sectionIndex = (int) ($query['section_index'] ?? 0);
        if (! isset($this->snapshots[$releaseId])) {
            return null;
        }

        $snapshot = $this->snapshots[$releaseId];
        if ($snapshot->status !== 'sealed_published') {
            return null;
        }

        if (isset($query['expected_source_revision']) && (int) $query['expected_source_revision'] !== $snapshot->sourceRevision) {
            return null;
        }

        foreach ($snapshot->fragments as $fragment) {
            if ((int) ($fragment['section_index'] ?? -1) === $sectionIndex) {
                return $fragment + [
                    'release_id' => $snapshot->releaseId,
                    'snapshot_id' => $snapshot->snapshotId,
                    'source_revision' => $snapshot->sourceRevision,
                    'rights_revision' => $snapshot->rightsRevision,
                    'witness_kind' => self::WITNESS_KIND,
                ];
            }
        }

        return null;
    }

    public function invalidateCorpusRelease(array $command): CorpusReleaseSnapshot
    {
        $releaseId = (string) $command['release_id'];
        $reason = (string) ($command['reason'] ?? 'rights_revoked');
        $prior = $this->snapshots[$releaseId] ?? new CorpusReleaseSnapshot(
            releaseId: $releaseId,
            sourceId: (string) ($command['source_id'] ?? ''),
            sourceRevision: (int) ($command['source_revision'] ?? 1),
            rightsRevision: (int) ($command['rights_revision'] ?? 1),
            originalVersionId: (string) ($command['original_version_id'] ?? ''),
            originalSha256: str_repeat('a', 64),
            chunkSetId: '01JLIBCHUNKSET000000000001',
            generationId: '01JLIBGENERATION0000000001',
            snapshotId: '01JLIBSNAPSHOT000000000001',
            status: 'sealed_published',
            fragments: [],
            invalidatedConsumers: [],
            witnessKind: self::WITNESS_KIND,
        );

        $invalidated = new CorpusReleaseSnapshot(
            releaseId: $prior->releaseId,
            sourceId: $prior->sourceId,
            sourceRevision: $prior->sourceRevision,
            rightsRevision: $prior->rightsRevision,
            originalVersionId: $prior->originalVersionId,
            originalSha256: $prior->originalSha256,
            chunkSetId: $prior->chunkSetId,
            generationId: $prior->generationId,
            snapshotId: $prior->snapshotId,
            status: $reason === 'rights_revoked' ? 'invalidated_revoked' : 'invalidated_corrected',
            fragments: [],
            invalidatedConsumers: ['derivatives', 'corpus', 'profile_binding', 'summary', 'index', 'cache'],
            witnessKind: self::WITNESS_KIND,
        );

        $this->snapshots[$releaseId] = $invalidated;

        return $invalidated;
    }
}
