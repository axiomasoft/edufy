<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Rights;

use Carbon\CarbonImmutable;
use ContentStudio\Application\Ports\Knowledge\KbCacheInvalidatorPort;
use ContentStudio\Application\Ports\Knowledge\MaterialOriginalCustodyPort;
use ContentStudio\Application\Ports\Knowledge\MaterialRightsAuthorityPort;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbMaterialOriginal;
use ContentStudio\Domain\Knowledge\Models\KbMaterialProcessingAttempt;
use ContentStudio\Domain\Knowledge\Models\KbMaterialRightsRevision;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use DomainException;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class MaterialRightsLifecycleService
{
    public const int MAX_ORIGINAL_BYTES = 33_554_432;

    /** @var list<string> */
    public const array ALLOWED_CONTENT_TYPES = [
        'application/pdf',
        'application/epub+zip',
        'text/plain',
        'text/markdown',
        'image/png',
        'image/jpeg',
    ];

    /** @var list<string> */
    public const array ALLOWED_RIGHTS_BASES = [
        'public_domain',
        'publisher_license',
        'author_assignment',
        'editorial_original',
        'platform_compiled_basis',
    ];

    /** @var list<string> */
    public const array CANONICAL_ACTIONS = [
        'acquisition.storage',
        'ocr.extraction',
        'model.inference',
        'embedding.indexing',
        'transformation.publication',
        'human.original_access',
        'human.derivative_access',
        'provider.transfer',
        'model.training',
        'lesson.read',
    ];

    public function __construct(
        private readonly MaterialOriginalCustodyPort $originalCustody,
        private readonly MaterialRightsAuthorityPort $rightsAuthority,
        private readonly KbCacheInvalidatorPort $cacheInvalidator,
        private readonly AuditPort $audit,
    ) {}

    /**
     * @param  array{
     *   operation_id: string,
     *   source_id: string,
     *   expected_source_revision: int,
     *   file_version_id: string,
     *   version_number: int,
     *   sha256: string,
     *   size_bytes: int,
     *   content_type: string,
     *   actor_id: string,
     *   scan_status?: mixed
     * }  $command
     */
    public function bindOriginal(array $command): KbMaterialOriginal
    {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('Original binding must not be invoked inside an ambient SQL transaction.');
        }

        if (array_key_exists('scan_status', $command)) {
            throw new InvalidArgumentException('Retired Q05 scan_status cannot be used as original admission basis.');
        }

        $operationId = $this->requireUuid($command['operation_id'] ?? null, 'operation_id');
        $sourceId = $this->requireUuid($command['source_id'] ?? null, 'source_id');
        $expectedSourceRevision = $this->requirePositiveInt($command['expected_source_revision'] ?? null, 'expected_source_revision');
        $fileVersionId = $this->requireUuid($command['file_version_id'] ?? null, 'file_version_id');
        $versionNumber = $this->requirePositiveInt($command['version_number'] ?? null, 'version_number');
        $sha256 = $this->requireSha256($command['sha256'] ?? null, 'sha256');
        $sizeBytes = $this->requirePositiveInt($command['size_bytes'] ?? null, 'size_bytes');
        if ($sizeBytes > self::MAX_ORIGINAL_BYTES) {
            throw new InvalidArgumentException('Original material exceeds the 32 MiB byte-safety ceiling.');
        }
        $contentType = trim((string) ($command['content_type'] ?? ''));
        if (! in_array($contentType, self::ALLOWED_CONTENT_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported material original content_type [{$contentType}].");
        }
        $actorId = $this->requireUuid($command['actor_id'] ?? null, 'actor_id');

        $inputHash = hash('sha256', json_encode([
            'source_id' => $sourceId,
            'expected_source_revision' => $expectedSourceRevision,
            'file_version_id' => $fileVersionId,
            'version_number' => $versionNumber,
            'sha256' => $sha256,
            'size_bytes' => $sizeBytes,
            'content_type' => $contentType,
        ], JSON_THROW_ON_ERROR));

        $existingByOp = KbMaterialOriginal::query()->where('operation_id', $operationId)->first();
        if ($existingByOp !== null) {
            if ($existingByOp->input_hash !== $inputHash || $existingByOp->bound_by !== $actorId) {
                throw new DomainException('Original binding operation_id conflict: payload or actor mismatch.');
            }

            return $existingByOp;
        }

        $verified = $this->originalCustody->verifyOriginalVersion(
            fileVersionId: $fileVersionId,
            versionNumber: $versionNumber,
            sha256: $sha256,
            sizeBytes: $sizeBytes,
            contentType: $contentType,
            actorId: $actorId,
        );

        if (isset($verified['scan_status']) && $verified['scan_status'] !== null) {
            throw new DomainException('Retired Q05 scan_status cannot be accepted from custody verification.');
        }

        if (
            ($verified['files_owner'] ?? null) !== 'vaulter'
            || ($verified['file_version_id'] ?? null) !== $fileVersionId
            || ($verified['version_number'] ?? null) !== $versionNumber
            || strtolower((string) ($verified['sha256'] ?? '')) !== $sha256
            || ($verified['size_bytes'] ?? null) !== $sizeBytes
            || ($verified['content_type'] ?? null) !== $contentType
            || trim((string) ($verified['custody_receipt_ref'] ?? '')) === ''
        ) {
            throw new DomainException('Material original custody verification mismatched declared file version or bytes.');
        }

        $custodyReceiptRef = trim((string) $verified['custody_receipt_ref']);

        /** @var KbMaterialOriginal $bound */
        $bound = DB::transaction(function () use (
            $operationId,
            $sourceId,
            $expectedSourceRevision,
            $fileVersionId,
            $versionNumber,
            $sha256,
            $sizeBytes,
            $contentType,
            $custodyReceiptRef,
            $inputHash,
            $actorId,
        ): KbMaterialOriginal {
            $replay = KbMaterialOriginal::query()->where('operation_id', $operationId)->lockForUpdate()->first();
            if ($replay !== null) {
                if ($replay->input_hash !== $inputHash || $replay->bound_by !== $actorId) {
                    throw new DomainException('Original binding operation_id conflict: payload or actor mismatch.');
                }

                return $replay;
            }

            $source = KbSource::query()->whereKey($sourceId)->lockForUpdate()->firstOrFail();
            if ($source->source_revision !== $expectedSourceRevision) {
                throw new DomainException("Source revision mismatch: expected {$expectedSourceRevision}, actual {$source->source_revision}.");
            }

            $activeOriginals = KbMaterialOriginal::query()
                ->where('source_id', $source->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->get();

            foreach ($activeOriginals as $priorOriginal) {
                if (
                    $priorOriginal->file_version_id === $fileVersionId
                    && $priorOriginal->version_number === $versionNumber
                    && $priorOriginal->sha256 !== $sha256
                ) {
                    throw new DomainException('Silent byte replacement on the same file_version_id/version_number is forbidden.');
                }

                if ($priorOriginal->version_number >= $versionNumber && $priorOriginal->source_revision === $source->source_revision) {
                    throw new DomainException('New original binding on the same source revision must advance version_number.');
                }

                $priorOriginal->update(['status' => 'superseded']);
            }

            $now = CarbonImmutable::now('UTC');
            $original = KbMaterialOriginal::query()->create([
                'id' => (string) Str::uuid7(),
                'source_id' => $source->id,
                'source_revision' => $source->source_revision,
                'edition_kind' => $source->edition_kind->value,
                'files_owner' => 'vaulter',
                'file_version_id' => $fileVersionId,
                'version_number' => $versionNumber,
                'sha256' => $sha256,
                'size_bytes' => $sizeBytes,
                'content_type' => $contentType,
                'custody_receipt_ref' => $custodyReceiptRef,
                'operation_id' => $operationId,
                'input_hash' => $inputHash,
                'bound_by' => $actorId,
                'status' => 'active',
                'created_at' => $now,
            ]);

            KbMaterialProcessingAttempt::query()
                ->where('source_id', $source->id)
                ->where('status', 'in_progress')
                ->lockForUpdate()
                ->get()
                ->each(function (KbMaterialProcessingAttempt $attempt) use ($now): void {
                    $attempt->update([
                        'status' => 'withheld_stale',
                        'withheld_reason' => 'original_superseded',
                        'resolved_at' => $now,
                    ]);
                });

            $this->writeAudit(
                action: 'kb_source.original_bound',
                actorId: $actorId,
                targetId: $source->id,
                context: [
                    'original_id' => $original->id,
                    'source_revision' => $source->source_revision,
                    'file_version_id' => $fileVersionId,
                    'version_number' => $versionNumber,
                    'sha256' => $sha256,
                    'custody_receipt_ref' => $custodyReceiptRef,
                    'operation_id' => $operationId,
                ],
                at: $now,
            );

            return $original;
        });

        $this->invalidateSourceTopics($sourceId);

        return $bound;
    }

    /**
     * @param  array<string, mixed>  $editionAttributes
     */
    public function updateSourceEdition(string $sourceId, array $editionAttributes, string $actorId): KbSource
    {
        $allowedKeys = [
            'source_type',
            'edition_kind',
            'original_edition_source_id',
            'authors',
            'original_author',
            'original_publication_year',
            'publisher',
            'first_lawful_publication_year',
            'title',
        ];

        $filtered = array_intersect_key($editionAttributes, array_flip($allowedKeys));
        if ($filtered === []) {
            throw new InvalidArgumentException('Edition update requires at least one edition attribute.');
        }

        /** @var KbSource $updated */
        $updated = DB::transaction(function () use ($sourceId, $filtered, $actorId): KbSource {
            $source = KbSource::query()->whereKey($sourceId)->lockForUpdate()->firstOrFail();
            $beforeRevision = $source->source_revision;
            $source->fill($filtered);
            if (DB::getDriverName() !== 'pgsql') {
                $source->source_revision = $beforeRevision + 1;
            }
            $source->save();
            $source->refresh();

            $now = CarbonImmutable::now('UTC');
            KbMaterialProcessingAttempt::query()
                ->where('source_id', $source->id)
                ->where('status', 'in_progress')
                ->lockForUpdate()
                ->get()
                ->each(function (KbMaterialProcessingAttempt $attempt) use ($now): void {
                    $attempt->update([
                        'status' => 'withheld_stale',
                        'withheld_reason' => 'source_revision_advanced',
                        'resolved_at' => $now,
                    ]);
                });

            $this->writeAudit(
                action: 'kb_source.edition_revision_advanced',
                actorId: $actorId,
                targetId: $source->id,
                context: [
                    'before_source_revision' => $beforeRevision,
                    'after_source_revision' => $source->source_revision,
                ],
                at: $now,
            );

            return $source;
        });

        $this->invalidateSourceTopics($sourceId);

        return $updated;
    }

    /**
     * @param  array{
     *   operation_id: string,
     *   source_id: string,
     *   expected_source_revision: int,
     *   original_id: string,
     *   expected_predecessor_revision?: int|null,
     *   reviewer_id: string,
     *   evidence_ref: string,
     *   rights_basis: string,
     *   basis_reference: string,
     *   processing_policy_ref: string,
     *   processing_policy_revision: string,
     *   allowed_actions: list<string>,
     *   denied_actions?: list<string>,
     *   allowed_purposes: list<string>,
     *   allowed_audiences: list<string>,
     *   age_min?: int|null,
     *   age_max?: int|null,
     *   unbounded_age_adjudicated?: bool,
     *   allowed_regions: list<string>,
     *   provider_residency_constraints?: list<string>,
     *   cross_border_allowed?: bool,
     *   effective_from: string|CarbonImmutable,
     *   expires_at?: string|CarbonImmutable|null,
     *   indefinite_term_adjudicated?: bool
     * }  $command
     */
    public function recordRightsRevision(array $command): KbMaterialRightsRevision
    {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('Rights revision adjudication must not be invoked inside an ambient SQL transaction.');
        }

        $operationId = $this->requireUuid($command['operation_id'] ?? null, 'operation_id');
        $sourceId = $this->requireUuid($command['source_id'] ?? null, 'source_id');
        $expectedSourceRevision = $this->requirePositiveInt($command['expected_source_revision'] ?? null, 'expected_source_revision');
        $originalId = $this->requireUuid($command['original_id'] ?? null, 'original_id');
        $expectedPredecessorRevision = array_key_exists('expected_predecessor_revision', $command) && $command['expected_predecessor_revision'] !== null
            ? $this->requirePositiveInt($command['expected_predecessor_revision'], 'expected_predecessor_revision')
            : null;
        $reviewerId = $this->requireUuid($command['reviewer_id'] ?? null, 'reviewer_id');
        $evidenceRef = $this->requireNonEmptyString($command['evidence_ref'] ?? null, 'evidence_ref');
        $rightsBasis = $this->requireNonEmptyString($command['rights_basis'] ?? null, 'rights_basis');
        if (! in_array($rightsBasis, self::ALLOWED_RIGHTS_BASES, true)) {
            throw new InvalidArgumentException("Unsupported rights_basis [{$rightsBasis}].");
        }
        $basisReference = $this->requireNonEmptyString($command['basis_reference'] ?? null, 'basis_reference');
        $processingPolicyRef = $this->requireNonEmptyString($command['processing_policy_ref'] ?? null, 'processing_policy_ref');
        $processingPolicyRevision = $this->requireNonEmptyString($command['processing_policy_revision'] ?? null, 'processing_policy_revision');

        $allowedActions = $this->normalizeStringList($command['allowed_actions'] ?? [], 'allowed_actions', allowEmpty: false);
        foreach ($allowedActions as $action) {
            if (! in_array($action, self::CANONICAL_ACTIONS, true)) {
                throw new InvalidArgumentException("Unknown processing action [{$action}].");
            }
        }

        $deniedActions = $this->normalizeStringList($command['denied_actions'] ?? [], 'denied_actions', allowEmpty: true);
        foreach ($deniedActions as $action) {
            if (! in_array($action, self::CANONICAL_ACTIONS, true)) {
                throw new InvalidArgumentException("Unknown denied processing action [{$action}].");
            }
        }
        foreach (['model.training', 'provider.transfer'] as $defaultDenied) {
            if (! in_array($defaultDenied, $allowedActions, true) && ! in_array($defaultDenied, $deniedActions, true)) {
                $deniedActions[] = $defaultDenied;
            }
        }
        sort($deniedActions);

        if (array_intersect($allowedActions, $deniedActions) !== []) {
            throw new InvalidArgumentException('allowed_actions and denied_actions must not overlap.');
        }

        $allowedPurposes = $this->normalizeStringList($command['allowed_purposes'] ?? [], 'allowed_purposes', allowEmpty: false);
        $allowedAudiences = $this->normalizeStringList($command['allowed_audiences'] ?? [], 'allowed_audiences', allowEmpty: false);
        $allowedRegions = $this->normalizeStringList($command['allowed_regions'] ?? [], 'allowed_regions', allowEmpty: false);
        $providerResidencyConstraints = $this->normalizeStringList(
            $command['provider_residency_constraints'] ?? [],
            'provider_residency_constraints',
            allowEmpty: true,
        );
        $crossBorderAllowed = (bool) ($command['cross_border_allowed'] ?? false);

        if (in_array('provider.transfer', $allowedActions, true) && $providerResidencyConstraints === [] && ! $crossBorderAllowed) {
            throw new InvalidArgumentException('provider.transfer requires explicit provider_residency_constraints or cross_border_allowed.');
        }

        $ageMin = $command['age_min'] ?? null;
        $ageMax = $command['age_max'] ?? null;
        $requestUnboundedAge = (bool) ($command['unbounded_age_adjudicated'] ?? false);
        if ($ageMin !== null || $ageMax !== null) {
            if (! is_int($ageMin) || ! is_int($ageMax) || $ageMin < 0 || $ageMin > $ageMax) {
                throw new InvalidArgumentException('age_min and age_max must be valid non-negative bounds with age_min <= age_max.');
            }
            $requestUnboundedAge = false;
        } elseif (! $requestUnboundedAge) {
            throw new InvalidArgumentException('Missing age bounds require explicit unbounded_age_adjudicated=true.');
        }

        $effectiveFrom = $this->parseTimestamp($command['effective_from'] ?? null, 'effective_from');
        $expiresAt = isset($command['expires_at']) && $command['expires_at'] !== null
            ? $this->parseTimestamp($command['expires_at'], 'expires_at')
            : null;
        $requestIndefiniteTerm = (bool) ($command['indefinite_term_adjudicated'] ?? false);
        if ($expiresAt !== null) {
            if (! $expiresAt->gt($effectiveFrom)) {
                throw new InvalidArgumentException('expires_at must be strictly greater than effective_from.');
            }
            $requestIndefiniteTerm = false;
        } elseif (! $requestIndefiniteTerm) {
            throw new InvalidArgumentException('Null expires_at requires explicit indefinite_term_adjudicated=true.');
        }

        $inputHash = hash('sha256', json_encode([
            'source_id' => $sourceId,
            'expected_source_revision' => $expectedSourceRevision,
            'original_id' => $originalId,
            'expected_predecessor_revision' => $expectedPredecessorRevision,
            'evidence_ref' => $evidenceRef,
            'rights_basis' => $rightsBasis,
            'basis_reference' => $basisReference,
            'processing_policy_ref' => $processingPolicyRef,
            'processing_policy_revision' => $processingPolicyRevision,
            'allowed_actions' => $allowedActions,
            'denied_actions' => $deniedActions,
            'allowed_purposes' => $allowedPurposes,
            'allowed_audiences' => $allowedAudiences,
            'age_min' => $ageMin,
            'age_max' => $ageMax,
            'unbounded_age_adjudicated' => $requestUnboundedAge,
            'allowed_regions' => $allowedRegions,
            'provider_residency_constraints' => $providerResidencyConstraints,
            'cross_border_allowed' => $crossBorderAllowed,
            'effective_from' => $effectiveFrom->toIso8601ZuluString(),
            'expires_at' => $expiresAt?->toIso8601ZuluString(),
            'indefinite_term_adjudicated' => $requestIndefiniteTerm,
        ], JSON_THROW_ON_ERROR));

        $existingByOp = KbMaterialRightsRevision::query()->where('operation_id', $operationId)->first();
        if ($existingByOp !== null) {
            if ($existingByOp->input_hash !== $inputHash || $existingByOp->reviewer_id !== $reviewerId) {
                throw new DomainException('Rights revision operation_id conflict: payload or reviewer mismatch.');
            }

            return $existingByOp;
        }

        $authority = $this->rightsAuthority->authorizeRightsRevision(
            reviewerId: $reviewerId,
            sourceId: $sourceId,
            sourceRevision: $expectedSourceRevision,
            originalId: $originalId,
            rightsBasis: $rightsBasis,
            evidenceRef: $evidenceRef,
            processingPolicyRef: $processingPolicyRef,
            processingPolicyRevision: $processingPolicyRevision,
            allowedActions: $allowedActions,
            allowedPurposes: $allowedPurposes,
            allowedRegions: $allowedRegions,
            requestIndefiniteTerm: $requestIndefiniteTerm,
            requestUnboundedAge: $requestUnboundedAge,
        );

        $authorityReceiptRef = trim((string) ($authority['authority_receipt_ref'] ?? ''));
        if (
            $authorityReceiptRef === ''
            || ($authority['processing_policy_ref'] ?? null) !== $processingPolicyRef
            || ($authority['processing_policy_revision'] ?? null) !== $processingPolicyRevision
        ) {
            throw new DomainException('Authority port rejected or mismatched processing policy revision.');
        }

        if ($requestIndefiniteTerm && ($authority['indefinite_term_adjudicated'] ?? false) !== true) {
            throw new DomainException('Authority port did not adjudicate indefinite term.');
        }

        if ($requestUnboundedAge && ($authority['unbounded_age_adjudicated'] ?? false) !== true) {
            throw new DomainException('Authority port did not adjudicate unbounded age.');
        }

        /** @var KbMaterialRightsRevision $created */
        $created = DB::transaction(function () use (
            $operationId,
            $sourceId,
            $expectedSourceRevision,
            $originalId,
            $expectedPredecessorRevision,
            $inputHash,
            $reviewerId,
            $authorityReceiptRef,
            $evidenceRef,
            $rightsBasis,
            $basisReference,
            $processingPolicyRef,
            $processingPolicyRevision,
            $allowedActions,
            $deniedActions,
            $allowedPurposes,
            $allowedAudiences,
            $ageMin,
            $ageMax,
            $requestUnboundedAge,
            $allowedRegions,
            $providerResidencyConstraints,
            $crossBorderAllowed,
            $effectiveFrom,
            $expiresAt,
            $requestIndefiniteTerm,
        ): KbMaterialRightsRevision {
            $replay = KbMaterialRightsRevision::query()->where('operation_id', $operationId)->lockForUpdate()->first();
            if ($replay !== null) {
                if ($replay->input_hash !== $inputHash || $replay->reviewer_id !== $reviewerId) {
                    throw new DomainException('Rights revision operation_id conflict: payload or reviewer mismatch.');
                }

                return $replay;
            }

            $source = KbSource::query()->whereKey($sourceId)->lockForUpdate()->firstOrFail();
            if ($source->legal_status !== KbLegalStatus::Approved) {
                throw new DomainException('Rights revision requires an Approved KbSource.');
            }
            if ($source->source_revision !== $expectedSourceRevision) {
                throw new DomainException("Source revision mismatch: expected {$expectedSourceRevision}, actual {$source->source_revision}.");
            }

            $original = KbMaterialOriginal::query()->whereKey($originalId)->lockForUpdate()->firstOrFail();
            if (
                $original->source_id !== $source->id
                || $original->source_revision !== $source->source_revision
                || $original->status !== 'active'
            ) {
                throw new DomainException('Original material binding is not active for the current source revision.');
            }

            $priorRevisions = KbMaterialRightsRevision::query()
                ->where('source_id', $source->id)
                ->orderByDesc('rights_revision')
                ->lockForUpdate()
                ->get();

            $latest = $priorRevisions->first();
            $currentMaxRevision = $latest?->rights_revision;
            if ($expectedPredecessorRevision !== $currentMaxRevision) {
                $expectedLabel = $expectedPredecessorRevision ?? 'none';
                $actualLabel = $currentMaxRevision ?? 'none';
                throw new DomainException("Rights revision predecessor mismatch: expected {$expectedLabel}, actual {$actualLabel}.");
            }

            $nextRevision = ($currentMaxRevision ?? 0) + 1;
            $now = CarbonImmutable::now('UTC');
            $revisionId = (string) Str::uuid7();

            foreach ($priorRevisions as $prior) {
                if ($prior->status === 'active') {
                    $prior->update([
                        'status' => 'superseded',
                        'superseded_by_id' => $revisionId,
                    ]);
                }
            }

            $revision = KbMaterialRightsRevision::query()->create([
                'id' => $revisionId,
                'source_id' => $source->id,
                'source_revision' => $source->source_revision,
                'original_id' => $original->id,
                'rights_revision' => $nextRevision,
                'predecessor_id' => $latest?->id,
                'superseded_by_id' => null,
                'operation_id' => $operationId,
                'input_hash' => $inputHash,
                'reviewer_id' => $reviewerId,
                'authority_receipt_ref' => $authorityReceiptRef,
                'evidence_ref' => $evidenceRef,
                'rights_basis' => $rightsBasis,
                'basis_reference' => $basisReference,
                'processing_policy_ref' => $processingPolicyRef,
                'processing_policy_revision' => $processingPolicyRevision,
                'allowed_actions' => $allowedActions,
                'denied_actions' => $deniedActions,
                'allowed_purposes' => $allowedPurposes,
                'allowed_audiences' => $allowedAudiences,
                'age_min' => $ageMin,
                'age_max' => $ageMax,
                'unbounded_age_adjudicated' => $requestUnboundedAge,
                'allowed_regions' => $allowedRegions,
                'provider_residency_constraints' => $providerResidencyConstraints,
                'cross_border_allowed' => $crossBorderAllowed,
                'effective_from' => $effectiveFrom,
                'expires_at' => $expiresAt,
                'indefinite_term_adjudicated' => $requestIndefiniteTerm,
                'status' => 'active',
                'created_at' => $now,
            ]);

            $this->writeAudit(
                action: 'kb_source.rights_revision_recorded',
                actorId: $reviewerId,
                targetId: $source->id,
                context: [
                    'rights_revision_id' => $revision->id,
                    'rights_revision' => $revision->rights_revision,
                    'predecessor_id' => $revision->predecessor_id,
                    'source_revision' => $source->source_revision,
                    'original_id' => $original->id,
                    'rights_basis' => $rightsBasis,
                    'authority_receipt_ref' => $authorityReceiptRef,
                    'operation_id' => $operationId,
                ],
                at: $now,
            );

            return $revision;
        });

        $this->invalidateSourceTopics($sourceId);

        return $created;
    }

    /**
     * @param  array{
     *   operation_id: string,
     *   source_id: string,
     *   rights_revision: int,
     *   actor_id: string,
     *   reason: string,
     *   revoked_at?: string|CarbonImmutable|null
     * }  $command
     */
    public function revokeRightsRevision(array $command): KbMaterialRightsRevision
    {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('Rights revocation must not be invoked inside an ambient SQL transaction.');
        }

        $operationId = $this->requireUuid($command['operation_id'] ?? null, 'operation_id');
        $sourceId = $this->requireUuid($command['source_id'] ?? null, 'source_id');
        $rightsRevisionNum = $this->requirePositiveInt($command['rights_revision'] ?? null, 'rights_revision');
        $actorId = $this->requireUuid($command['actor_id'] ?? null, 'actor_id');
        $reason = $this->requireNonEmptyString($command['reason'] ?? null, 'reason');
        $revokedAt = isset($command['revoked_at']) && $command['revoked_at'] !== null
            ? $this->parseTimestamp($command['revoked_at'], 'revoked_at')
            : CarbonImmutable::now('UTC');

        $existingByRevokeOp = KbMaterialRightsRevision::query()
            ->where('revoke_operation_id', $operationId)
            ->first();
        if ($existingByRevokeOp !== null) {
            if (
                $existingByRevokeOp->source_id !== $sourceId
                || $existingByRevokeOp->rights_revision !== $rightsRevisionNum
                || $existingByRevokeOp->revoked_by !== $actorId
                || $existingByRevokeOp->revoke_reason !== $reason
            ) {
                throw new DomainException('Rights revocation operation_id conflict: payload or actor mismatch.');
            }

            return $existingByRevokeOp;
        }

        $authority = $this->rightsAuthority->authorizeRightsRevocation(
            actorId: $actorId,
            sourceId: $sourceId,
            rightsRevision: $rightsRevisionNum,
            reason: $reason,
        );
        $authorityReceiptRef = trim((string) ($authority['authority_receipt_ref'] ?? ''));
        if ($authorityReceiptRef === '') {
            throw new DomainException('Authority port did not return a receipt for rights revocation.');
        }

        /** @var KbMaterialRightsRevision $revoked */
        $revoked = DB::transaction(function () use (
            $operationId,
            $sourceId,
            $rightsRevisionNum,
            $actorId,
            $reason,
            $revokedAt,
            $authorityReceiptRef,
        ): KbMaterialRightsRevision {
            $replay = KbMaterialRightsRevision::query()
                ->where('revoke_operation_id', $operationId)
                ->lockForUpdate()
                ->first();
            if ($replay !== null) {
                if (
                    $replay->source_id !== $sourceId
                    || $replay->rights_revision !== $rightsRevisionNum
                    || $replay->revoked_by !== $actorId
                    || $replay->revoke_reason !== $reason
                ) {
                    throw new DomainException('Rights revocation operation_id conflict: payload or actor mismatch.');
                }

                return $replay;
            }

            $source = KbSource::query()->whereKey($sourceId)->lockForUpdate()->firstOrFail();
            $revision = KbMaterialRightsRevision::query()
                ->where('source_id', $source->id)
                ->where('rights_revision', $rightsRevisionNum)
                ->lockForUpdate()
                ->firstOrFail();

            if ($revision->status !== 'active') {
                throw new DomainException("Rights revision {$rightsRevisionNum} is already {$revision->status} and cannot be revoked.");
            }

            $revision->update([
                'status' => 'revoked',
                'revoked_by' => $actorId,
                'revoked_at' => $revokedAt,
                'revoke_reason' => $reason,
                'revoke_operation_id' => $operationId,
            ]);

            KbMaterialProcessingAttempt::query()
                ->where('rights_revision_id', $revision->id)
                ->where('status', 'in_progress')
                ->lockForUpdate()
                ->get()
                ->each(function (KbMaterialProcessingAttempt $attempt) use ($revokedAt): void {
                    $attempt->update([
                        'status' => 'withheld_revoked',
                        'withheld_reason' => 'rights_revision_revoked',
                        'resolved_at' => $revokedAt,
                    ]);
                });

            $this->writeAudit(
                action: 'kb_source.rights_revision_revoked',
                actorId: $actorId,
                targetId: $source->id,
                context: [
                    'rights_revision_id' => $revision->id,
                    'rights_revision' => $revision->rights_revision,
                    'reason' => $reason,
                    'authority_receipt_ref' => $authorityReceiptRef,
                    'operation_id' => $operationId,
                ],
                at: $revokedAt,
            );

            return $revision->refresh();
        });

        $this->invalidateSourceTopics($sourceId);

        return $revoked;
    }

    /**
     * @param  array{
     *   purpose?: string,
     *   region?: string,
     *   audience?: string|null,
     *   student_age?: int|null,
     *   provider_residency?: string|null,
     *   is_cross_border?: bool,
     *   expected_original_sha256?: string|null,
     *   at?: CarbonImmutable|string|null,
     *   require_external_policy_check?: bool
     * }  $context
     */
    public function evaluateProcessing(string $sourceId, string $action, array $context = []): MaterialProcessingEvaluation
    {
        if (! in_array($action, self::CANONICAL_ACTIONS, true)) {
            return MaterialProcessingEvaluation::deny('unknown_action', $sourceId);
        }

        $at = isset($context['at']) && $context['at'] !== null
            ? $this->parseTimestamp($context['at'], 'at')
            : CarbonImmutable::now('UTC');
        $purpose = trim((string) ($context['purpose'] ?? 'knowledge.publication'));
        $region = trim((string) ($context['region'] ?? 'RU'));
        $audience = isset($context['audience']) && $context['audience'] !== null ? trim((string) $context['audience']) : null;
        $studentAge = $context['student_age'] ?? null;
        $providerResidency = isset($context['provider_residency']) && $context['provider_residency'] !== null
            ? trim((string) $context['provider_residency'])
            : null;
        $isCrossBorder = (bool) ($context['is_cross_border'] ?? false);
        $expectedSha256 = isset($context['expected_original_sha256']) && $context['expected_original_sha256'] !== null
            ? strtolower(trim((string) $context['expected_original_sha256']))
            : null;
        $requireExternalPolicyCheck = (bool) ($context['require_external_policy_check'] ?? false);

        $source = KbSource::query()->find($sourceId);
        if ($source === null || $source->legal_status !== KbLegalStatus::Approved) {
            return MaterialProcessingEvaluation::deny('source_not_approved', $sourceId);
        }

        $activeOriginal = KbMaterialOriginal::query()
            ->where('source_id', $source->id)
            ->where('source_revision', $source->source_revision)
            ->where('status', 'active')
            ->latest('version_number')
            ->first();

        if ($activeOriginal === null) {
            return MaterialProcessingEvaluation::deny('original_missing_or_stale', $sourceId);
        }

        if ($expectedSha256 !== null && strtolower($activeOriginal->sha256) !== $expectedSha256) {
            return MaterialProcessingEvaluation::deny('original_hash_mismatch', $sourceId);
        }

        $latestRights = KbMaterialRightsRevision::query()
            ->where('source_id', $source->id)
            ->orderByDesc('rights_revision')
            ->first();

        if ($latestRights === null) {
            return MaterialProcessingEvaluation::deny('rights_revision_missing', $sourceId);
        }

        if ($latestRights->status === 'revoked' || $latestRights->revoked_at !== null) {
            return MaterialProcessingEvaluation::deny('rights_revoked', $sourceId);
        }

        if ($latestRights->status !== 'active') {
            return MaterialProcessingEvaluation::deny('rights_not_active', $sourceId);
        }

        if ($latestRights->source_revision !== $source->source_revision) {
            return MaterialProcessingEvaluation::deny('source_revision_stale', $sourceId);
        }

        if ($latestRights->original_id !== $activeOriginal->id) {
            return MaterialProcessingEvaluation::deny('original_binding_stale', $sourceId);
        }

        if ($at->lt($latestRights->effective_from)) {
            return MaterialProcessingEvaluation::deny('rights_not_yet_effective', $sourceId);
        }

        if ($latestRights->expires_at !== null) {
            if (! $at->lt($latestRights->expires_at)) {
                return MaterialProcessingEvaluation::deny('rights_expired', $sourceId);
            }
        } elseif (! $latestRights->indefinite_term_adjudicated) {
            return MaterialProcessingEvaluation::deny('indefinite_term_unadjudicated', $sourceId);
        }

        if (
            in_array($action, $latestRights->denied_actions, true)
            || ! in_array($action, $latestRights->allowed_actions, true)
        ) {
            return MaterialProcessingEvaluation::deny('action_not_permitted', $sourceId);
        }

        if (! in_array($purpose, $latestRights->allowed_purposes, true)) {
            return MaterialProcessingEvaluation::deny('purpose_not_permitted', $sourceId);
        }

        if (! in_array($region, $latestRights->allowed_regions, true)) {
            return MaterialProcessingEvaluation::deny('region_not_permitted', $sourceId);
        }

        if ($isCrossBorder && ! $latestRights->cross_border_allowed) {
            return MaterialProcessingEvaluation::deny('cross_border_not_permitted', $sourceId);
        }

        if (
            $providerResidency !== null
            && $latestRights->provider_residency_constraints !== []
            && ! in_array($providerResidency, $latestRights->provider_residency_constraints, true)
        ) {
            return MaterialProcessingEvaluation::deny('provider_residency_not_permitted', $sourceId);
        }

        if ($audience !== null && ! in_array($audience, $latestRights->allowed_audiences, true)) {
            return MaterialProcessingEvaluation::deny('audience_not_permitted', $sourceId);
        }

        if ($studentAge !== null) {
            if ($latestRights->age_min !== null && $latestRights->age_max !== null) {
                if ($studentAge < $latestRights->age_min || $studentAge > $latestRights->age_max) {
                    return MaterialProcessingEvaluation::deny('age_out_of_bounds', $sourceId);
                }
            } elseif (! $latestRights->unbounded_age_adjudicated) {
                return MaterialProcessingEvaluation::deny('age_unadjudicated', $sourceId);
            }
        }

        if ($requireExternalPolicyCheck) {
            if (DB::transactionLevel() > 0) {
                throw new DomainException('External processing policy check must not run inside an active SQL transaction.');
            }
            $accepted = $this->rightsAuthority->isProcessingPolicyRevisionAccepted(
                processingPolicyRef: $latestRights->processing_policy_ref,
                processingPolicyRevision: $latestRights->processing_policy_revision,
                action: $action,
                purpose: $purpose,
                region: $region,
                providerResidency: $providerResidency,
            );
            if (! $accepted) {
                return MaterialProcessingEvaluation::deny('processing_policy_rejected', $sourceId);
            }
        }

        return MaterialProcessingEvaluation::allow(
            sourceId: $source->id,
            sourceRevision: $source->source_revision,
            originalId: $activeOriginal->id,
            rightsRevisionId: $latestRights->id,
            rightsRevision: $latestRights->rights_revision,
        );
    }

    /**
     * @param  array{
     *   operation_id: string,
     *   source_id: string,
     *   action: string,
     *   purpose: string,
     *   region: string,
     *   provider_residency?: string|null,
     *   is_cross_border?: bool,
     *   actor_id: string,
     *   started_at?: CarbonImmutable|string|null
     * }  $command
     */
    public function startProcessing(array $command): KbMaterialProcessingAttempt
    {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('Processing start admission must not be invoked inside an ambient SQL transaction.');
        }

        $operationId = $this->requireUuid($command['operation_id'] ?? null, 'operation_id');
        $sourceId = $this->requireUuid($command['source_id'] ?? null, 'source_id');
        $action = $this->requireNonEmptyString($command['action'] ?? null, 'action');
        $purpose = $this->requireNonEmptyString($command['purpose'] ?? null, 'purpose');
        $region = $this->requireNonEmptyString($command['region'] ?? null, 'region');
        $providerResidency = isset($command['provider_residency']) && $command['provider_residency'] !== null
            ? trim((string) $command['provider_residency'])
            : null;
        $isCrossBorder = (bool) ($command['is_cross_border'] ?? false);
        $actorId = $this->requireUuid($command['actor_id'] ?? null, 'actor_id');
        $startedAt = isset($command['started_at']) && $command['started_at'] !== null
            ? $this->parseTimestamp($command['started_at'], 'started_at')
            : CarbonImmutable::now('UTC');

        $inputHash = hash('sha256', json_encode([
            'source_id' => $sourceId,
            'action' => $action,
            'purpose' => $purpose,
            'region' => $region,
            'provider_residency' => $providerResidency,
            'is_cross_border' => $isCrossBorder,
        ], JSON_THROW_ON_ERROR));

        $existing = KbMaterialProcessingAttempt::query()->find($operationId);
        if ($existing !== null) {
            if ($existing->input_hash !== $inputHash || $existing->actor_id !== $actorId) {
                throw new DomainException('Processing attempt operation_id conflict: payload or actor mismatch.');
            }

            return $existing;
        }

        $evaluation = $this->evaluateProcessing($sourceId, $action, [
            'purpose' => $purpose,
            'region' => $region,
            'provider_residency' => $providerResidency,
            'is_cross_border' => $isCrossBorder,
            'at' => $startedAt,
            'require_external_policy_check' => true,
        ]);

        if (! $evaluation->allowed) {
            throw new DomainException("Material processing denied before start: {$evaluation->reason}.");
        }

        return DB::transaction(function () use (
            $operationId,
            $evaluation,
            $action,
            $purpose,
            $region,
            $providerResidency,
            $actorId,
            $inputHash,
            $startedAt,
        ): KbMaterialProcessingAttempt {
            $replay = KbMaterialProcessingAttempt::query()->whereKey($operationId)->lockForUpdate()->first();
            if ($replay !== null) {
                if ($replay->input_hash !== $inputHash || $replay->actor_id !== $actorId) {
                    throw new DomainException('Processing attempt operation_id conflict: payload or actor mismatch.');
                }

                return $replay;
            }

            return KbMaterialProcessingAttempt::query()->create([
                'id' => $operationId,
                'source_id' => (string) $evaluation->sourceId,
                'source_revision' => (int) $evaluation->sourceRevision,
                'original_id' => (string) $evaluation->originalId,
                'rights_revision_id' => (string) $evaluation->rightsRevisionId,
                'rights_revision' => (int) $evaluation->rightsRevision,
                'action' => $action,
                'purpose' => $purpose,
                'region' => $region,
                'provider_residency' => $providerResidency,
                'actor_id' => $actorId,
                'input_hash' => $inputHash,
                'status' => 'in_progress',
                'result_ref' => null,
                'withheld_reason' => null,
                'started_at' => $startedAt,
                'resolved_at' => null,
            ]);
        });
    }

    public function completeProcessing(
        string $operationId,
        string $resultRef,
        ?CarbonImmutable $completedAt = null,
    ): KbMaterialProcessingAttempt {
        $resolvedAt = $completedAt ?? CarbonImmutable::now('UTC');
        $trimmedResultRef = $this->requireNonEmptyString($resultRef, 'result_ref');

        return DB::transaction(function () use ($operationId, $trimmedResultRef, $resolvedAt): KbMaterialProcessingAttempt {
            $attempt = KbMaterialProcessingAttempt::query()->whereKey($operationId)->lockForUpdate()->firstOrFail();
            if ($attempt->status !== 'in_progress') {
                return $attempt;
            }

            $source = KbSource::query()->whereKey($attempt->source_id)->lockForUpdate()->firstOrFail();
            $original = KbMaterialOriginal::query()->whereKey($attempt->original_id)->lockForUpdate()->firstOrFail();
            $rights = KbMaterialRightsRevision::query()->whereKey($attempt->rights_revision_id)->lockForUpdate()->firstOrFail();

            $withheldStatus = null;
            $withheldReason = null;

            if ($rights->status === 'revoked' || $rights->revoked_at !== null) {
                $withheldStatus = 'withheld_revoked';
                $withheldReason = 'rights_revision_revoked';
            } elseif ($rights->expires_at !== null && ! $resolvedAt->lt($rights->expires_at)) {
                $withheldStatus = 'withheld_expired';
                $withheldReason = 'rights_expired_before_commit';
            } elseif (
                $source->legal_status !== KbLegalStatus::Approved
                || $source->source_revision !== $attempt->source_revision
                || $original->status !== 'active'
                || $rights->status !== 'active'
            ) {
                $withheldStatus = 'withheld_stale';
                $withheldReason = 'source_or_rights_superseded';
            }

            if ($withheldStatus !== null) {
                $attempt->update([
                    'status' => $withheldStatus,
                    'result_ref' => null,
                    'withheld_reason' => $withheldReason,
                    'resolved_at' => $resolvedAt,
                ]);

                $this->writeAudit(
                    action: 'kb_source.processing_withheld',
                    actorId: $attempt->actor_id,
                    targetId: $source->id,
                    context: [
                        'operation_id' => $attempt->id,
                        'action' => $attempt->action,
                        'status' => $withheldStatus,
                        'withheld_reason' => $withheldReason,
                    ],
                    at: $resolvedAt,
                );

                return $attempt->refresh();
            }

            $attempt->update([
                'status' => 'committed',
                'result_ref' => $trimmedResultRef,
                'withheld_reason' => null,
                'resolved_at' => $resolvedAt,
            ]);

            $this->writeAudit(
                action: 'kb_source.processing_committed',
                actorId: $attempt->actor_id,
                targetId: $source->id,
                context: [
                    'operation_id' => $attempt->id,
                    'action' => $attempt->action,
                    'result_ref' => $trimmedResultRef,
                    'rights_revision' => $attempt->rights_revision,
                ],
                at: $resolvedAt,
            );

            return $attempt->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function writeAudit(
        string $action,
        string $actorId,
        string $targetId,
        array $context,
        CarbonImmutable $at,
    ): void {
        $this->audit->write(new AuditRecord(
            action: $action,
            actorId: $actorId,
            schoolId: null,
            objectType: 'kb_sources',
            objectId: $targetId,
            payload: $context,
            createdAt: $at->toDateTimeImmutable(),
        ));
    }

    private function invalidateSourceTopics(string $sourceId): void
    {
        $topicIds = KbEntry::query()
            ->where('source_id', $sourceId)
            ->distinct()
            ->pluck('topic_id');
        foreach ($topicIds as $topicId) {
            if (is_string($topicId) && $topicId !== '') {
                $this->cacheInvalidator->touchTopicInTransaction($topicId);
            }
        }
    }

    private function requireUuid(mixed $value, string $field): string
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new InvalidArgumentException("Field [{$field}] must be a valid UUID.");
        }

        return strtolower($value);
    }

    private function requirePositiveInt(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 1) {
            throw new InvalidArgumentException("Field [{$field}] must be a positive integer.");
        }

        return $value;
    }

    private function requireSha256(mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match('/^[0-9a-f]{64}$/i', $value) !== 1) {
            throw new InvalidArgumentException("Field [{$field}] must be a 64-character hex SHA-256 digest.");
        }

        return strtolower($value);
    }

    private function requireNonEmptyString(mixed $value, string $field): string
    {
        $trimmed = is_string($value) ? trim($value) : '';
        if ($trimmed === '') {
            throw new InvalidArgumentException("Field [{$field}] must be a non-empty string.");
        }

        return $trimmed;
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $value, string $field, bool $allowEmpty): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Field [{$field}] must be an array of strings.");
        }

        $normalized = [];
        foreach ($value as $item) {
            $trimmed = $this->requireNonEmptyString($item, $field);
            $normalized[$trimmed] = $trimmed;
        }

        $result = array_values($normalized);
        sort($result);
        if (! $allowEmpty && $result === []) {
            throw new InvalidArgumentException("Field [{$field}] must not be empty.");
        }

        return $result;
    }

    private function parseTimestamp(mixed $value, string $field): CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value->utc();
        }
        if (is_string($value) && trim($value) !== '') {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        }

        throw new InvalidArgumentException("Field [{$field}] must be a valid timestamp.");
    }
}
