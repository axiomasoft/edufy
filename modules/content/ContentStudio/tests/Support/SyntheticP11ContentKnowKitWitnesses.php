<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Support;

use ContentStudio\Application\Ports\Knowledge\MaterialOriginalCustodyPort;
use ContentStudio\Application\Ports\Knowledge\MaterialRightsAuthorityPort;
use ContentStudio\Contracts\FilesBinding\ContentOriginalFilesBindingPort;
use ContentStudio\Contracts\FilesBinding\ContentOriginalFilesBindingReceipt;
use ContentStudio\Contracts\KnowKit\KnowKitBookExtractionPort;
use ContentStudio\Contracts\KnowKit\KnowKitCorpusReleaseReceipt;
use ContentStudio\Contracts\KnowKit\KnowKitExtractionFragment;
use DomainException;

final class SyntheticP11ContentKnowKitWitnesses implements
    ContentOriginalFilesBindingPort,
    KnowKitBookExtractionPort,
    MaterialOriginalCustodyPort,
    MaterialRightsAuthorityPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_CONTENT_KNOWKIT_FILES_P11_WITNESS';

    /** @var array<string, ContentOriginalFilesBindingReceipt> */
    private array $bindingsByOp = [];

    /** @var array<string, string> */
    private array $bindingHashesByOp = [];

    /** @var array<string, KnowKitCorpusReleaseReceipt> */
    private array $releasesById = [];

    public function verifyOriginalVersion(
        string $fileVersionId,
        int $versionNumber,
        string $sha256,
        int $sizeBytes,
        string $contentType,
        string $actorId,
    ): array {
        return [
            'files_owner' => 'vaulter',
            'file_version_id' => $fileVersionId,
            'version_number' => $versionNumber,
            'sha256' => strtolower($sha256),
            'size_bytes' => $sizeBytes,
            'content_type' => $contentType,
            'custody_receipt_ref' => 'vaulter-rcpt-'.substr($sha256, 0, 16),
            'witness_kind' => self::WITNESS_KIND,
        ];
    }

    public function authorizeRightsRevision(
        string $reviewerId,
        string $sourceId,
        int $sourceRevision,
        string $originalId,
        string $rightsBasis,
        string $evidenceRef,
        string $processingPolicyRef,
        string $processingPolicyRevision,
        array $allowedActions,
        array $allowedPurposes,
        array $allowedRegions,
        bool $requestIndefiniteTerm,
        bool $requestUnboundedAge,
    ): array {
        return [
            'authority_receipt_ref' => 'azguard-rights-'.substr(hash('sha256', $sourceId.':'.$sourceRevision), 0, 16),
            'processing_policy_ref' => $processingPolicyRef,
            'processing_policy_revision' => $processingPolicyRevision,
            'indefinite_term_adjudicated' => $requestIndefiniteTerm,
            'unbounded_age_adjudicated' => $requestUnboundedAge,
            'witness_kind' => self::WITNESS_KIND,
        ];
    }

    public function authorizeRightsRevocation(
        string $actorId,
        string $sourceId,
        int $rightsRevision,
        string $reason,
    ): array {
        return [
            'authority_receipt_ref' => 'azguard-revoke-'.substr(hash('sha256', $sourceId.':'.$rightsRevision), 0, 16),
            'witness_kind' => self::WITNESS_KIND,
        ];
    }

    public function isProcessingPolicyRevisionAccepted(
        string $processingPolicyRef,
        string $processingPolicyRevision,
        string $action,
        string $purpose,
        string $region,
        ?string $providerResidency = null,
    ): bool {
        return $processingPolicyRef !== '' && $processingPolicyRevision !== '';
    }

    public function evaluateProcessingPolicy(
        string $sourceId,
        int $sourceRevision,
        int $rightsRevision,
        string $processingPolicyRef,
        string $processingPolicyRevision,
        string $action,
        string $purpose,
        string $region,
        ?string $audience,
        ?int $studentAge,
        ?string $providerResidency,
        bool $isCrossBorder,
    ): array {
        return [
            'allowed' => true,
            'reason' => null,
            'policy_receipt_ref' => 'azguard-eval-1',
            'witness_kind' => self::WITNESS_KIND,
        ];
    }

    public function bindOriginalToFiles(array $command): ContentOriginalFilesBindingReceipt
    {
        $operationId = (string) $command['operation_id'];
        $sourceId = (string) $command['source_id'];
        $sourceRevision = (int) $command['source_revision'];
        $originalId = (string) $command['original_id'];
        $rightsRevision = (int) $command['rights_revision'];
        $fileVersionId = (string) $command['file_version_id'];
        $versionNumber = (int) $command['version_number'];
        $sha256 = strtolower((string) $command['sha256']);
        $sizeBytes = (int) $command['size_bytes'];
        $contentType = (string) $command['content_type'];

        $fingerprint = hash('sha256', json_encode([
            'source_id' => $sourceId,
            'source_revision' => $sourceRevision,
            'original_id' => $originalId,
            'rights_revision' => $rightsRevision,
            'file_version_id' => $fileVersionId,
            'version_number' => $versionNumber,
            'sha256' => $sha256,
            'size_bytes' => $sizeBytes,
            'content_type' => $contentType,
        ], JSON_THROW_ON_ERROR));

        if (isset($this->bindingsByOp[$operationId])) {
            if ($this->bindingHashesByOp[$operationId] !== $fingerprint) {
                throw new DomainException('Idempotent replay conflict for Content original Files binding.');
            }

            return $this->bindingsByOp[$operationId];
        }

        $status = (string) ($command['simulated_status'] ?? 'committed');
        $commerceStatus = (string) ($command['commerce_capture_status'] ?? 'not_required');

        $receipt = new ContentOriginalFilesBindingReceipt(
            operationId: $operationId,
            sourceId: $sourceId,
            sourceRevision: $sourceRevision,
            originalId: $originalId,
            rightsRevision: $rightsRevision,
            fileVersionId: $fileVersionId,
            versionNumber: $versionNumber,
            sha256: $sha256,
            sizeBytes: $sizeBytes,
            contentType: $contentType,
            custodyReceiptRef: 'content-files-rcpt-'.substr($fingerprint, 0, 16),
            bindingAuthority: 'content_runtime',
            status: $status,
            originalDisclosureAllowed: $status === 'committed' && ($command['allow_original_disclosure'] ?? false) === true,
            sectionReadAllowed: $status === 'committed',
            commerceCaptureStatus: $commerceStatus,
            witnessKind: self::WITNESS_KIND,
        );

        $this->bindingsByOp[$operationId] = $receipt;
        $this->bindingHashesByOp[$operationId] = $fingerprint;

        return $receipt;
    }

    public function reconcileOriginalBinding(array $query): ContentOriginalFilesBindingReceipt
    {
        $operationId = (string) $query['operation_id'];
        if (! isset($this->bindingsByOp[$operationId])) {
            return new ContentOriginalFilesBindingReceipt(
                operationId: $operationId,
                sourceId: (string) ($query['source_id'] ?? ''),
                sourceRevision: (int) ($query['source_revision'] ?? 1),
                originalId: (string) ($query['original_id'] ?? ''),
                rightsRevision: (int) ($query['rights_revision'] ?? 1),
                fileVersionId: (string) ($query['file_version_id'] ?? ''),
                versionNumber: 1,
                sha256: str_repeat('0', 64),
                sizeBytes: 1,
                contentType: 'application/pdf',
                custodyReceiptRef: '',
                bindingAuthority: 'content_runtime',
                status: 'not_applied',
                originalDisclosureAllowed: false,
                sectionReadAllowed: false,
                commerceCaptureStatus: 'not_required',
                witnessKind: self::WITNESS_KIND,
            );
        }

        $prior = $this->bindingsByOp[$operationId];
        $status = ($query['rights_revoked'] ?? false) === true
            ? 'revoked'
            : ($prior->status === 'unknown' ? 'committed' : $prior->status);

        $updated = new ContentOriginalFilesBindingReceipt(
            operationId: $prior->operationId,
            sourceId: $prior->sourceId,
            sourceRevision: $prior->sourceRevision,
            originalId: $prior->originalId,
            rightsRevision: $prior->rightsRevision,
            fileVersionId: $prior->fileVersionId,
            versionNumber: $prior->versionNumber,
            sha256: $prior->sha256,
            sizeBytes: $prior->sizeBytes,
            contentType: $prior->contentType,
            custodyReceiptRef: $prior->custodyReceiptRef,
            bindingAuthority: $prior->bindingAuthority,
            status: $status,
            originalDisclosureAllowed: $status === 'committed' && $prior->originalDisclosureAllowed,
            sectionReadAllowed: $status === 'committed',
            commerceCaptureStatus: $prior->commerceCaptureStatus,
            witnessKind: self::WITNESS_KIND,
        );

        $this->bindingsByOp[$operationId] = $updated;

        return $updated;
    }

    public function checkOriginalAndSectionVisibility(array $query): array
    {
        $mode = (string) ($query['mode'] ?? 'section_read');
        $sourceRevision = (int) ($query['source_revision'] ?? 1);
        $expectedRevision = (int) ($query['expected_source_revision'] ?? $sourceRevision);
        $rightsRevision = (int) ($query['rights_revision'] ?? 1);

        if ($sourceRevision !== $expectedRevision) {
            return [
                'allowed' => false,
                'mode' => $mode,
                'reason' => 'stale_source_revision',
                'source_revision' => $sourceRevision,
                'rights_revision' => $rightsRevision,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        if (($query['rights_revoked'] ?? false) === true || ($query['rights_expired'] ?? false) === true) {
            return [
                'allowed' => false,
                'mode' => $mode,
                'reason' => 'rights_revoked_or_expired',
                'source_revision' => $sourceRevision,
                'rights_revision' => $rightsRevision,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        if ($mode === 'full_original_download' && ($query['caller_handler'] ?? '') === 'community_section_visibility') {
            return [
                'allowed' => false,
                'mode' => $mode,
                'reason' => 'community_section_handler_cannot_authorize_original_download',
                'source_revision' => $sourceRevision,
                'rights_revision' => $rightsRevision,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        if (in_array($mode, ['model_training', 'provider_transfer'], true) && ($query['explicit_action_grant'] ?? false) !== true) {
            return [
                'allowed' => false,
                'mode' => $mode,
                'reason' => 'training_and_provider_transfer_denied_by_default',
                'source_revision' => $sourceRevision,
                'rights_revision' => $rightsRevision,
                'witness_kind' => self::WITNESS_KIND,
            ];
        }

        return [
            'allowed' => true,
            'mode' => $mode,
            'reason' => 'authorized_content_visibility',
            'source_revision' => $sourceRevision,
            'rights_revision' => $rightsRevision,
            'witness_kind' => self::WITNESS_KIND,
        ];
    }

    public function extractAndReviewBook(array $command): array
    {
        $sourceId = (string) $command['source_id'];
        $sourceRevision = (int) ($command['source_revision'] ?? 1);
        $rightsRevision = (int) ($command['rights_revision'] ?? 1);
        $fileVersionId = (string) $command['file_version_id'];
        $originalSha256 = strtolower((string) $command['original_sha256']);
        $parserVersion = (string) $command['parser_version'];
        $ocrVersion = (string) $command['ocr_version'];
        $schemaVersion = (string) $command['schema_version'];
        $reviewerId = (string) ($command['reviewer_id'] ?? '01950000-0000-7000-8000-000000000999');

        /** @var list<array<string, mixed>> $rawSections */
        $rawSections = $command['raw_sections'] ?? [
            [
                'section_index' => 0,
                'chapter_title' => 'Глава 1. Линейные уравнения',
                'page_span' => '12-14',
                'text' => 'Линейным уравнением с одной переменной называется уравнение вида ax = b.',
                'answer_key' => false,
                'formula_loss' => false,
                'prompt_injection' => false,
            ],
        ];

        $fragments = [];
        foreach ($rawSections as $idx => $sec) {
            $text = (string) $sec['text'];
            $hasAnswerKey = (bool) ($sec['answer_key'] ?? false);
            $hasFormulaLoss = (bool) ($sec['formula_loss'] ?? false);
            $hasInjection = (bool) ($sec['prompt_injection'] ?? false);

            $needsReview = $hasAnswerKey || $hasFormulaLoss || $hasInjection || ($sec['force_needs_review'] ?? false) === true;

            $fragments[] = new KnowKitExtractionFragment(
                fragmentId: sprintf('0195KK00-0000-7000-8000-%012d', $idx + 1),
                sourceId: $sourceId,
                sourceRevision: $sourceRevision,
                rightsRevision: $rightsRevision,
                fileVersionId: $fileVersionId,
                originalSha256: $originalSha256,
                sectionIndex: (int) ($sec['section_index'] ?? $idx),
                chapterTitle: (string) ($sec['chapter_title'] ?? 'Глава'),
                pageSpan: (string) ($sec['page_span'] ?? '1-2'),
                text: $text,
                textSha256: 'sha-256:'.hash('sha256', $text),
                parserVersion: $parserVersion,
                ocrVersion: $ocrVersion,
                schemaVersion: $schemaVersion,
                hasAnswerKeyContamination: $hasAnswerKey,
                hasFormulaOrTableLoss: $hasFormulaLoss,
                hasPromptInjection: $hasInjection,
                reviewStatus: $needsReview ? 'needs_review' : 'approved',
                reviewedBy: $needsReview ? null : $reviewerId,
            );
        }

        return $fragments;
    }

    public function releaseCorpus(array $command): KnowKitCorpusReleaseReceipt
    {
        $releaseId = (string) ($command['release_id'] ?? '0195REL0-0000-7000-8000-000000000001');
        $sourceId = (string) $command['source_id'];
        $sourceRevision = (int) ($command['source_revision'] ?? 1);
        $rightsRevision = (int) ($command['rights_revision'] ?? 1);
        $originalId = (string) $command['original_id'];
        $originalSha256 = strtolower((string) $command['original_sha256']);

        /** @var list<KnowKitExtractionFragment> $fragments */
        $fragments = $command['fragments'] ?? [];
        $fragmentIds = array_map(static fn (KnowKitExtractionFragment $f): string => $f->fragmentId, $fragments);

        $receipt = new KnowKitCorpusReleaseReceipt(
            releaseId: $releaseId,
            sourceId: $sourceId,
            sourceRevision: $sourceRevision,
            rightsRevision: $rightsRevision,
            originalId: $originalId,
            originalSha256: $originalSha256,
            chunkSetId: '01JCHUNKSET000000000000001',
            generationId: '01JGENERATION0000000000001',
            snapshotId: '01JSNAPSHOT000000000000001',
            status: 'published',
            fragmentIds: $fragmentIds,
            invalidatedTargets: [],
            annotatedHistoricalRunIds: [],
            witnessKind: self::WITNESS_KIND,
        );

        $this->releasesById[$releaseId] = $receipt;

        return $receipt;
    }

    public function invalidateCorpus(array $command): KnowKitCorpusReleaseReceipt
    {
        $releaseId = (string) $command['release_id'];
        $reason = (string) $command['reason'];
        $historicalRunIds = array_values(array_map('strval', (array) ($command['historical_run_ids'] ?? [])));

        $prior = $this->releasesById[$releaseId] ?? new KnowKitCorpusReleaseReceipt(
            releaseId: $releaseId,
            sourceId: (string) ($command['source_id'] ?? ''),
            sourceRevision: (int) ($command['source_revision'] ?? 1),
            rightsRevision: (int) ($command['rights_revision'] ?? 1),
            originalId: (string) ($command['original_id'] ?? ''),
            originalSha256: (string) ($command['original_sha256'] ?? str_repeat('a', 64)),
            chunkSetId: '01JCHUNKSET000000000000001',
            generationId: '01JGENERATION0000000000001',
            snapshotId: '01JSNAPSHOT000000000000001',
            status: 'published',
            fragmentIds: [],
            invalidatedTargets: [],
            annotatedHistoricalRunIds: [],
            witnessKind: self::WITNESS_KIND,
        );

        $invalidated = new KnowKitCorpusReleaseReceipt(
            releaseId: $prior->releaseId,
            sourceId: $prior->sourceId,
            sourceRevision: $prior->sourceRevision,
            rightsRevision: $prior->rightsRevision,
            originalId: $prior->originalId,
            originalSha256: $prior->originalSha256,
            chunkSetId: $prior->chunkSetId,
            generationId: $prior->generationId,
            snapshotId: $prior->snapshotId,
            status: $reason === 'rights_revoked' ? 'invalidated_revoked' : 'invalidated_corrected',
            fragmentIds: [],
            invalidatedTargets: ['derivatives', 'corpus', 'profile_binding', 'summary', 'index', 'cache'],
            annotatedHistoricalRunIds: $historicalRunIds,
            witnessKind: self::WITNESS_KIND,
        );

        $this->releasesById[$releaseId] = $invalidated;

        return $invalidated;
    }
}
