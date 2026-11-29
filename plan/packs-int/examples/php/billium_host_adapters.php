<?php

declare(strict_types=1);

/**
 * Эталонные хостовые SPI-адаптеры Billium в `apps/commerce` (`modules/commerce/Billing`, v4.0).
 *
 * Пространства имён и FQCN каждого класса строго совпадают 1:1 с `examples/config/edufy-billing-host.php`
 * и поэтапной поставкой `P5.1`–`P5.4` (Audit B3 #8, #9, #10, #29, #34):
 *   - `Billing\Infrastructure\Billium\Documents\*` (`P5.2`: `VaulterDocumentStorage`, `StatutoryRetentionCalculator`, ...)
 *   - `Billing\Infrastructure\Billium\Tax\*` (`P5.2`: `EdufyRatingTaxSnapshotAdapter`, `EdufyDocumentTaxSnapshotAdapter`, ...)
 *   - `Billing\Infrastructure\Billium\Payments\*` (`P5.3`: `YooKassaAbsenceVerifier`)
 *   - `Billing\Infrastructure\Billium\Cutover\*` (`P5.4`: `BilliumQualifiedMoneyAdapter`, `CreditUnitCapabilityCheck`, ...)
 */

namespace Billing\Infrastructure\Billium\Documents {

    use Billium\Documents\Contracts\DocumentStorage;
    use Billium\Documents\Data\ReadBlobGrantRequest;
    use Billium\Documents\Data\StoredBlob;
    use Billium\Documents\Data\StoreRenderBlob;
    use Billium\Documents\Data\TemporaryBlobGrant;
    use DateTimeImmutable;
    use DateTimeZone;
    use Edufy\Wire\Client\CallContext;
    use Edufy\Wire\Client\WireClient;
    use Illuminate\Support\Facades\DB;
    use InvalidArgumentException;
    use LogicException;
    use RuntimeException;

    /**
     * Замороженная метаинформация документа, сохранённая Billing ДО вызова DocumentStorage::store()
     * и разрешаемая строго по `uploadKey` + `(sellerRef, environment)` (Audit B #6; A2 #31; B2 #12, #13; B3 #8).
     */
    final readonly class FrozenRenderDocumentMetadata
    {
        public function __construct(
            public string $uploadKey,
            public string $operationId,         // стабильный UUID, сохраняемый до первой попытки для идемпотентного replay
            public string $billingAccountRef,
            public string $legalDocumentRef,
            public string $documentNumber,
            public string $documentType,        // invoice | act | upd | credit_note | correction
            public DateTimeImmutable $issuedAt,
            public int $reportingYear,
            public ?string $schoolScopeId = null,      // UUID школы для school-scoped vault или null для platform scope
            public ?string $stagedUploadId = null,     // переиспользуемый UUID из v_upload_sessions (files.documents.uploads.init) при retry (> 15 MiB)
            public ?DateTimeImmutable $extendedHoldUntil = null,
        ) {}
    }

    interface DocumentRenderMetadataRepository
    {
        public function findByUploadKey(string $sellerRef, string $environment, string $uploadKey): FrozenRenderDocumentMetadata;

        public function persistStagedUploadId(string $sellerRef, string $environment, string $uploadKey, string $stagedUploadId): void;
    }

    /**
     * Клиент staged-загрузки для крупных документов > 15 MiB (Audit B3 #8):
     * создаёт реальную Vaulter-сессию `v_upload_sessions` (до 500 MiB) строго через
     * `files.documents.uploads.init` (`POST /internal/v1/document-uploads/init`),
     * а не через legacy `att_uploads` (лимит 32 MiB)!
     * Загружает чанки на `upload_chunk_url`, завершает через `complete_url` (`status = 'assembled'`)
     * и возвращает `staged_upload_id` (`v_upload_sessions.upload_id`), который проверяется Files
     * по `(tenant_id, drive_id, created_by)` и серверному SHA-256 собранных байтов.
     */
    interface VaulterStagedUploader
    {
        public function stageViaDocumentUploadsInit(
            string $driveProfile,
            ?string $schoolScopeId,
            string $filename,
            string $contentType,
            string $bytes,
            string $expectedSha256,
            string $idempotencyKey,
        ): string;
    }

    /**
     * Поставщик audience-bound credential (`files`) текущего авторизованного актора (B2 #13).
     */
    interface FilesActorCredentialProvider
    {
        public function credentialForActor(string $actorId): string;
    }

    /**
     * Расчёт обязательного срока хранения первичных учётных документов по 402-ФЗ ст. 29 (A2 #30; B2 #15).
     *
     * Правила v4.0:
     * - Маппинг вида документа -> категория хранения:
     *     `invoice | act | upd | credit_note | correction` => `'accounting_primary'` (пол `>= 5` лет).
     * - Конфигурационный минимум жёстко ограничен снизу: `max(5, $configuredYears)` — конфиг < 5 запрещён!
     * - Исключительная верхняя граница (exclusive upper bound):
     *     `(reportingYear + max(5, years) + 1)-01-01T00:00:00+00:00`
     *   (полночь 1 января следующего года, чтобы `clock_timestamp() < hold_until` покрывал ВСЮ последнюю
     *   секунду `23:59:59.999999` 31 декабря!).
     */
    final class StatutoryRetentionCalculator
    {
        public const int STATUTORY_ACCOUNTING_MIN_YEARS = 5;

        /** @var array<string, string> */
        private const array DOCUMENT_TYPE_TO_RETENTION_CATEGORY = [
            'invoice' => 'accounting_primary',
            'act' => 'accounting_primary',
            'upd' => 'accounting_primary',
            'credit_note' => 'accounting_primary',
            'correction' => 'accounting_primary',
            'tax_register' => 'tax_register',
            'crm_contract' => 'contract',
        ];

        /** @param array<string, int> $yearsAfterReportingYear */
        public function __construct(
            private readonly array $yearsAfterReportingYear = [
                'invoice' => 5,
                'act' => 5,
                'upd' => 5,
                'credit_note' => 5,
                'correction' => 5,
            ],
        ) {}

        public function retentionCategoryFor(string $documentType): string
        {
            return self::DOCUMENT_TYPE_TO_RETENTION_CATEGORY[$documentType]
                ?? throw new InvalidArgumentException('Unsupported documentType for statutory retention: '.$documentType);
        }

        public function computeHoldUntil(
            FrozenRenderDocumentMetadata $meta,
            ?DateTimeImmutable $packageRetentionPinnedUntil,
        ): DateTimeImmutable {
            $category = $this->retentionCategoryFor($meta->documentType);
            $configuredYears = $this->yearsAfterReportingYear[$meta->documentType] ?? self::STATUTORY_ACCOUNTING_MIN_YEARS;

            // Для accounting_primary и tax_register закон 402-ФЗ ст. 29 запрещает срок меньше 5 полных лет после отчётного года.
            $effectiveYears = in_array($category, ['accounting_primary', 'tax_register'], true)
                ? max(self::STATUTORY_ACCOUNTING_MIN_YEARS, $configuredYears)
                : max(1, $configuredYears);

            // Исключительная верхняя граница: полночь 1 января (reportingYear + effectiveYears + 1) UTC.
            $exclusiveBoundary = new DateTimeImmutable(
                sprintf('%04d-01-01T00:00:00+00:00', $meta->reportingYear + $effectiveYears + 1),
                new DateTimeZone('UTC'),
            );

            $effective = $exclusiveBoundary;
            if ($packageRetentionPinnedUntil !== null && $packageRetentionPinnedUntil > $effective) {
                $effective = $packageRetentionPinnedUntil->setTimezone(new DateTimeZone('UTC'));
            }
            if ($meta->extendedHoldUntil !== null && $meta->extendedHoldUntil > $effective) {
                $effective = $meta->extendedHoldUntil->setTimezone(new DateTimeZone('UTC'));
            }

            return $effective;
        }
    }

    /**
     * Эталон P5.2 (v4.0): `Billing\Infrastructure\Billium\Documents\VaulterDocumentStorage` в `apps/commerce`.
     *
     * Закрывает Audit A2 #30, #31; Audit B2 #12, #13, #53; Audit B3 #8, #29:
     * - Строит точный payload `files.documents.store_immutable` по закрытой схеме
     *   (БЕЗ top-level `upload_key`, БЕЗ int в `properties`, с обязательными `document_category`,
     *   `reporting_year`, каноническим `legal_hold.reason = 'statutory_accounting_402fz'`).
     * - Поддерживает ОБА пути загрузки: inline `content_base64` (`<= 15 MiB`) И staged `staged_upload_id`
     *   (`> 15 MiB` строго через `files.documents.uploads.init` -> `v_upload_sessions` до 500 MiB,
     *   с сохранением и переиспользованием `staged_upload_id` при retry!).
     * - Сохраняет составную ссылку `blobRef = "vaulter:{$nodeId}:{$revisionId}:{$blobRef}"` в `StoredBlob`,
     *   чтобы `issueReadGrant()` точно передавал `node_id`, `revision_id`, `blob_ref`, `actor_id` и читал
     *   канонический `data.result.stream_url`.
     * - Строго вне SQL-транзакции (P-3 adapter pre-TX `LogicException` guard; S13a).
     */
    final class VaulterDocumentStorage implements DocumentStorage
    {
        public const int INLINE_MAX_BYTES = 15_728_640; // 15 MiB

        private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

        public function __construct(
            private readonly WireClient $filesWire,
            private readonly DocumentRenderMetadataRepository $metadata,
            private readonly StatutoryRetentionCalculator $retention,
            private readonly VaulterStagedUploader $stagedUploader,
            private readonly FilesActorCredentialProvider $actorCredentials,
        ) {}

        public function store(StoreRenderBlob $command): StoredBlob
        {
            if (DB::connection()->transactionLevel() > 0) {
                throw new LogicException('VaulterDocumentStorage::store() must execute outside SQL transaction (P-3).');
            }

            $meta = $this->metadata->findByUploadKey($command->sellerRef, $command->environment, $command->uploadKey);
            $holdUntil = $this->retention->computeHoldUntil($meta, $command->retentionPinnedUntil);
            $actualSha256 = hash('sha256', $command->bytes);
            $byteSize = strlen($command->bytes);
            $safeNumber = (string) preg_replace('/[^a-zA-Z0-9_-]/', '_', $meta->documentNumber);
            $filename = sprintf('%s-%s.pdf', $meta->documentType, $safeNumber);

            $scope = $meta->schoolScopeId !== null
                ? ['type' => 'school', 'owner' => 'files', 'id' => $meta->schoolScopeId, 'purpose' => 'documents.store_immutable']
                : ['type' => 'platform', 'owner' => 'files', 'id' => null, 'purpose' => 'documents.store_immutable'];

            $context = new CallContext(
                operationId: $meta->operationId,
                correlationId: CallContext::uuid(),
                scope: $scope,
            );

            $payload = [
                'drive_profile' => 'billing_legal_docs',
                'folder_path' => sprintf(
                    '/%s/%s/%04d/%02d',
                    $command->environment,
                    $meta->documentType,
                    $meta->reportingYear,
                    (int) $meta->issuedAt->format('m'),
                ),
                'filename' => $filename,
                'content_type' => $command->contentType,
                'document_category' => $meta->documentType, // invoice | act | upd | credit_note | correction
                'reporting_year' => $meta->reportingYear,
                'legal_hold' => [
                    'reason' => 'statutory_accounting_402fz',
                    'requested_until' => $holdUntil->format(DATE_ATOM),
                ],
                'properties' => [
                    'seller_ref' => $command->sellerRef,
                    'environment' => $command->environment,
                    'billing_account_ref' => $meta->billingAccountRef,
                    'document_number' => $meta->documentNumber,
                    'legal_document_ref' => $meta->legalDocumentRef,
                    'upload_key' => $command->uploadKey,
                    'reporting_year' => (string) $meta->reportingYear,
                ],
                'expected_sha256' => $actualSha256,
            ];

            // oneOf: inline (<= 15 MiB) vs staged_upload_id (> 15 MiB строго через files.documents.uploads.init -> v_upload_sessions).
            if ($byteSize <= self::INLINE_MAX_BYTES) {
                $payload['content_base64'] = base64_encode($command->bytes);
            } else {
                $stagedUploadId = $meta->stagedUploadId;
                if ($stagedUploadId === null) {
                    $stagedUploadId = $this->stagedUploader->stageViaDocumentUploadsInit(
                        driveProfile: 'billing_legal_docs',
                        schoolScopeId: $meta->schoolScopeId,
                        filename: $filename,
                        contentType: $command->contentType,
                        bytes: $command->bytes,
                        expectedSha256: $actualSha256,
                        idempotencyKey: 'stage:'.$meta->operationId,
                    );
                    $this->metadata->persistStagedUploadId(
                        $command->sellerRef,
                        $command->environment,
                        $command->uploadKey,
                        $stagedUploadId,
                    );
                }
                $payload['staged_upload_id'] = $stagedUploadId;
            }

            $result = $this->filesWire->call('files.documents.store_immutable', $payload, $context);

            if (! $result->ok() || $result->pending() || ! is_array($result->data)) {
                throw new RuntimeException(sprintf(
                    'files.documents.store_immutable failed (error=%s, outcome=%s, uploadKey=%s)',
                    $result->error?->value ?? 'pending',
                    $result->outcome->value,
                    $command->uploadKey,
                ));
            }

            /** @var array{node_id: string, revision_id: string, blob_ref: string, sha256: string, size_bytes: int} $stored */
            $stored = $result->data['result'];

            $compoundBlobRef = sprintf('vaulter:%s:%s:%s', $stored['node_id'], $stored['revision_id'], $stored['blob_ref']);

            return new StoredBlob(
                blobRef: $compoundBlobRef,
                outputDigest: $command->outputDigest,
                contentType: $command->contentType,
                byteSize: $byteSize,
                replayed: $result->replayed,
            );
        }

        public function issueReadGrant(ReadBlobGrantRequest $request): TemporaryBlobGrant
        {
            if (DB::connection()->transactionLevel() > 0) {
                throw new LogicException('VaulterDocumentStorage::issueReadGrant() must execute outside SQL transaction (P-3).');
            }

            [$nodeId, $revisionId, $innerBlobRef] = self::parseCompoundBlobRef($request->blobRef);
            $actorId = self::extractActorUuid($request->actorRef);
            $actorCredential = $this->actorCredentials->credentialForActor($actorId);

            $scope = self::resolveScopeFromSellerRef($request->sellerRef, 'documents.issue_read_grant');
            $context = new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: $scope,
                actorCredential: $actorCredential,
            );

            $result = $this->filesWire->call('files.documents.issue_read_grant', [
                'node_id' => $nodeId,
                'revision_id' => $revisionId,
                'blob_ref' => $innerBlobRef,
                'actor_id' => $actorId,
                'ttl_seconds' => min(max(1, $request->ttlSeconds), 120),
                'purpose' => 'billing_legal_document_download',
            ], $context);

            if (! $result->ok() || $result->pending() || ! is_array($result->data)) {
                throw new RuntimeException('files.documents.issue_read_grant failed: '.($result->error?->value ?? 'pending'));
            }

            /** @var array{stream_url: string, expires_at: string, node_id: string, revision_id: string, blob_ref: string} $grant */
            $grant = $result->data['result'];

            return new TemporaryBlobGrant(
                blobRef: $request->blobRef,
                temporaryUrl: $grant['stream_url'],
                expiresAt: new DateTimeImmutable($grant['expires_at']),
            );
        }

        public function deleteOrphan(string $sellerRef, string $environment, string $blobRef): bool
        {
            // Первичные документы в billing_legal_docs защищены statutory hold (402-ФЗ ст. 29);
            // удаление недопустимо до снятия hold уполномоченной процедурой.
            return false;
        }

        /**
         * @return array{0: string, 1: string, 2: string}
         */
        private static function parseCompoundBlobRef(string $blobRef): array
        {
            $parts = explode(':', $blobRef, 4);
            if (count($parts) !== 4 || $parts[0] !== 'vaulter'
                || preg_match(self::UUID_PATTERN, $parts[1]) !== 1
                || preg_match(self::UUID_PATTERN, $parts[2]) !== 1
                || $parts[3] === '') {
                throw new InvalidArgumentException('Unsupported blobRef: expected vaulter:<node_id>:<revision_id>:<blob_ref>.');
            }

            return [strtolower($parts[1]), strtolower($parts[2]), $parts[3]];
        }

        private static function extractActorUuid(string $actorRef): string
        {
            $candidate = str_starts_with($actorRef, 'user:') ? substr($actorRef, 5) : $actorRef;
            if (preg_match(self::UUID_PATTERN, $candidate) !== 1) {
                throw new InvalidArgumentException('actorRef must contain a valid actor UUID: '.$actorRef);
            }

            return strtolower($candidate);
        }

        /** @return array{type: string, owner: string, id: ?string, purpose: string} */
        private static function resolveScopeFromSellerRef(string $sellerRef, string $purpose): array
        {
            if (str_starts_with($sellerRef, 'seller:school:')) {
                $schoolId = substr($sellerRef, strlen('seller:school:'));
                if (preg_match(self::UUID_PATTERN, $schoolId) === 1) {
                    return ['type' => 'school', 'owner' => 'files', 'id' => strtolower($schoolId), 'purpose' => $purpose];
                }
            }

            return ['type' => 'platform', 'owner' => 'files', 'id' => null, 'purpose' => $purpose];
        }
    }
}

namespace Billing\Infrastructure\Billium\Tax {

    use Billium\Documents\Contracts\DocumentTaxArithmetic;
    use Billium\Documents\Contracts\DocumentTaxSnapshotPort;
    use Billium\Documents\Data\DocumentTaxLineSnapshot;
    use Billium\Documents\Data\DocumentTaxSnapshot;
    use Billium\Documents\Data\TaxArithmeticLineInput;
    use Billium\Documents\Data\TaxSnapshotRequest;
    use Billium\Documents\Enums\TaxConvention;
    use Billium\Rating\Contracts\TaxSnapshotPort;
    use Billium\Rating\Data\Tax\TaxCorrectionPolicySnapshot;
    use Billium\Rating\Data\Tax\TaxCorrectionRequest;
    use Billium\Rating\Data\Tax\TaxResolutionRequest;
    use Billium\Rating\Data\Tax\TaxSnapshot;
    use Billium\Rating\Enums\TaxMode;
    use Billium\Rating\Enums\TaxSnapshotKind;
    use DateTimeImmutable;
    use DateTimeZone;
    use Illuminate\Support\Facades\DB;
    use InvalidArgumentException;
    use LogicException;
    use RuntimeException;

    /**
     * Исключение несовместимой налоговой конвенции черновика документа (Audit B3 #9):
     * `FinalizationStateReducer::validateSnapshotAgainstDraft()` (L139) жёстко отклоняет изменение
     * `$request->convention`, поэтому `TaxConvention::NoneDeclared` с облагаемой НДС строкой
     * обязан завершаться явной ошибкой, а не тихой подменой конвенции на `Exclusive`!
     */
    final class InvalidDocumentDraftConventionException extends RuntimeException {}

    final readonly class SellerTaxProfile
    {
        public function __construct(
            public string $sellerRef,
            public string $taxRegime,       // osno | usn_6 | usn_15 | npd
            public string $vatPayerStatus,  // standard | usn_vat_5 | usn_vat_7 | exempt
            public ?string $exemptionBasis, // edu_art_149_2_14 | usn_art_145_exempt | npd_422_fz | null
            public ?string $eduLicenseNumber,
            public int $profileRevision,
            public string $nonEducationalVatStatus = 'standard',
        ) {}
    }

    final readonly class ResolvedRuTaxRule
    {
        public function __construct(
            public string $policyVersion,
            public string $taxCode,
            public int $rateBps,
            public string $rateDecimal,
            public TaxMode $taxMode,
            public DateTimeImmutable $effectiveFrom,
            public ?string $noTaxReason,
            public string $evidenceDigest,
        ) {}
    }

    interface SellerTaxProfileRepository
    {
        public function findForSeller(string $sellerRef, DateTimeImmutable $at): SellerTaxProfile;
    }

    /**
     * Замороженный справочник маппинга `$request->componentRef` -> `operationCategory` для Rating (Audit B3 #9).
     * Реальный `Billium\Rating\Data\Tax\TaxResolutionRequest` передаёт `$componentRef`.
     */
    interface RatingComponentTaxCategoryRepository
    {
        public function categoryForComponent(string $sellerRef, string $environment, string $componentRef, DateTimeImmutable $at): string;
    }

    /**
     * Замороженная запись исходного налогового снимка Rating для `resolveCorrection()` (Audit B3 #9).
     * Реальный `Billium\Rating\Data\Tax\TaxCorrectionRequest` передаёт `$originalTaxSnapshotRef`
     * и `$originalTaxSnapshotDigest`.
     */
    final readonly class OriginalTaxSnapshotRecord
    {
        public function __construct(
            public string $snapshotRef,
            public string $snapshotDigest,
            public string $componentRef,
            public string $operationCategory,
        ) {}
    }

    interface OriginalTaxSnapshotRepository
    {
        public function findAndVerify(
            string $sellerRef,
            string $environment,
            string $originalTaxSnapshotRef,
            string $originalTaxSnapshotDigest,
        ): OriginalTaxSnapshotRecord;
    }

    final readonly class FrozenDocumentTaxBasis
    {
        /** @param array<string, string> $lineOperationCategories lineRef => operationCategory */
        public function __construct(
            public DateTimeImmutable $frozenTaxPoint,
            public array $lineOperationCategories,
        ) {}

        public function categoryForLine(string $lineRef, string $fallbackComponentRef): string
        {
            if (isset($this->lineOperationCategories[$lineRef])) {
                return $this->lineOperationCategories[$lineRef];
            }

            return match (true) {
                str_starts_with($fallbackComponentRef, 'edu.licensed.') => 'licensed_education',
                str_starts_with($fallbackComponentRef, 'ai.credits') => 'digital_credits',
                str_starts_with($fallbackComponentRef, 'merch.') => 'physical_goods',
                default => 'general_service',
            };
        }
    }

    interface DocumentTaxBasisRepository
    {
        public function findFrozenBasis(TaxSnapshotRequest $request): FrozenDocumentTaxBasis;
    }

    /**
     * Датированный калькулятор налоговой политики РФ с попозиционной категорией операции (Audit B #20; B2 #14, #15; B3 #9).
     * С 2026-01-01 стандартная ставка НДС = 22% (2200 bps); до 2026-01-01 = 20% (2000 bps).
     * Образовательное освобождение (пп. 14 п. 2 ст. 149 НК РФ) применяется ТОЛЬКО к категории `licensed_education`.
     */
    final class RussianTaxPolicyCalculator
    {
        public function __construct(
            private readonly SellerTaxProfileRepository $profiles,
        ) {}

        public function resolveRule(
            string $sellerRef,
            DateTimeImmutable $taxPoint,
            string $operationCategory = 'general_service',
        ): ResolvedRuTaxRule {
            $profile = $this->profiles->findForSeller($sellerRef, $taxPoint);
            $utcPoint = $taxPoint->setTimezone(new DateTimeZone('UTC'));
            $y2026 = new DateTimeImmutable('2026-01-01T00:00:00+00:00');

            if ($profile->exemptionBasis === 'edu_art_149_2_14' && $operationCategory === 'licensed_education') {
                if ($profile->eduLicenseNumber === null || $profile->eduLicenseNumber === '') {
                    throw new RuntimeException('Educational VAT exemption (art. 149) requires verified eduLicenseNumber.');
                }

                return new ResolvedRuTaxRule(
                    policyVersion: 'ru-tax-2026.2',
                    taxCode: 'RU_EXEMPT_EDU_ART_149_2_14',
                    rateBps: 0,
                    rateDecimal: '0.0000',
                    taxMode: TaxMode::NoneDeclared,
                    effectiveFrom: $y2026,
                    noTaxReason: 'Без НДС (пп. 14 п. 2 ст. 149 НК РФ, лицензия '.$profile->eduLicenseNumber.')',
                    evidenceDigest: self::evidenceDigest($sellerRef, $profile->profileRevision, $operationCategory, 'RU_EXEMPT_EDU_ART_149_2_14', 0, $utcPoint),
                );
            }

            $effectiveStatus = $profile->exemptionBasis === 'edu_art_149_2_14'
                ? $profile->nonEducationalVatStatus
                : $profile->vatPayerStatus;

            if ($effectiveStatus === 'exempt' || $effectiveStatus === 'usn_art_145_exempt') {
                $basis = $effectiveStatus === 'usn_art_145_exempt' ? 'usn_art_145_exempt' : $profile->exemptionBasis;
                if ($basis === null || $basis === '' || $basis === 'edu_art_149_2_14') {
                    throw new RuntimeException('Non-educational VAT exempt status requires explicit non-educational exemptionBasis.');
                }

                $reason = match ($basis) {
                    'usn_art_145_exempt' => 'Без НДС (освобождение по ст. 145 НК РФ)',
                    'npd_422_fz' => 'Без НДС (НПД, 422-ФЗ)',
                    default => throw new InvalidArgumentException('Unsupported exemptionBasis: '.$basis),
                };
                $taxCode = 'RU_EXEMPT_'.strtoupper($basis);

                return new ResolvedRuTaxRule(
                    policyVersion: 'ru-tax-2026.2',
                    taxCode: $taxCode,
                    rateBps: 0,
                    rateDecimal: '0.0000',
                    taxMode: TaxMode::NoneDeclared,
                    effectiveFrom: $y2026,
                    noTaxReason: $reason,
                    evidenceDigest: self::evidenceDigest($sellerRef, $profile->profileRevision, $operationCategory, $taxCode, 0, $utcPoint),
                );
            }

            if ($effectiveStatus === 'usn_vat_5') {
                return new ResolvedRuTaxRule(
                    policyVersion: 'ru-tax-2026.2',
                    taxCode: 'RU_USN_VAT_5',
                    rateBps: 500,
                    rateDecimal: '0.0500',
                    taxMode: TaxMode::Exclusive,
                    effectiveFrom: new DateTimeImmutable('2025-01-01T00:00:00+00:00'),
                    noTaxReason: null,
                    evidenceDigest: self::evidenceDigest($sellerRef, $profile->profileRevision, $operationCategory, 'RU_USN_VAT_5', 500, $utcPoint),
                );
            }

            if ($effectiveStatus === 'usn_vat_7') {
                return new ResolvedRuTaxRule(
                    policyVersion: 'ru-tax-2026.2',
                    taxCode: 'RU_USN_VAT_7',
                    rateBps: 700,
                    rateDecimal: '0.0700',
                    taxMode: TaxMode::Exclusive,
                    effectiveFrom: new DateTimeImmutable('2025-01-01T00:00:00+00:00'),
                    noTaxReason: null,
                    evidenceDigest: self::evidenceDigest($sellerRef, $profile->profileRevision, $operationCategory, 'RU_USN_VAT_7', 700, $utcPoint),
                );
            }

            $is2026OrLater = $utcPoint >= $y2026;
            $rateBps = $is2026OrLater ? 2200 : 2000;
            $rateDecimal = $is2026OrLater ? '0.2200' : '0.2000';
            $taxCode = $is2026OrLater ? 'RU_VAT_22' : 'RU_VAT_20';
            $effectiveFrom = $is2026OrLater ? $y2026 : new DateTimeImmutable('2019-01-01T00:00:00+00:00');

            return new ResolvedRuTaxRule(
                policyVersion: 'ru-tax-2026.2',
                taxCode: $taxCode,
                rateBps: $rateBps,
                rateDecimal: $rateDecimal,
                taxMode: TaxMode::Exclusive,
                effectiveFrom: $effectiveFrom,
                noTaxReason: null,
                evidenceDigest: self::evidenceDigest($sellerRef, $profile->profileRevision, $operationCategory, $taxCode, $rateBps, $utcPoint),
            );
        }

        private static function evidenceDigest(
            string $sellerRef,
            int $profileRevision,
            string $operationCategory,
            string $taxCode,
            int $rateBps,
            DateTimeImmutable $utcPoint,
        ): string {
            return hash('sha256', json_encode([
                'operation_category' => $operationCategory,
                'profile_revision' => $profileRevision,
                'rate_bps' => $rateBps,
                'seller_ref' => $sellerRef,
                'tax_code' => $taxCode,
                'tax_point' => $utcPoint->format(DATE_ATOM),
                'version' => 'ru-tax-evidence.v1',
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * SPI-адаптер №1 (Audit B #5; B2 #15; B3 #9, #29): `Billium\Rating\Contracts\TaxSnapshotPort`.
     *
     * Исправление v4.0 (B3 #9):
     * - `resolve(TaxResolutionRequest)`: определяет категорию строго из замороженного `$request->componentRef`
     *   через `RatingComponentTaxCategoryRepository`.
     * - `resolveCorrection(TaxCorrectionRequest)`: загружает и верифицирует исходный снимок строго по
     *   `$request->originalTaxSnapshotRef` + `$request->originalTaxSnapshotDigest` через
     *   `OriginalTaxSnapshotRepository` (проверяя `hash_equals` дайджеста и восстанавливая замороженную
     *   категорию операции!).
     */
    final class EdufyRatingTaxSnapshotAdapter implements TaxSnapshotPort
    {
        public function __construct(
            private readonly RussianTaxPolicyCalculator $calculator,
            private readonly RatingComponentTaxCategoryRepository $componentCategories,
            private readonly OriginalTaxSnapshotRepository $originalSnapshots,
        ) {}

        public function resolve(TaxResolutionRequest $request): TaxSnapshot
        {
            if (DB::connection()->transactionLevel() > 0) {
                throw new LogicException('TaxSnapshotPort::resolve() must run outside SQL transaction.');
            }

            $operationCategory = $this->componentCategories->categoryForComponent(
                sellerRef: $request->sellerRef,
                environment: $request->environment,
                componentRef: $request->componentRef,
                at: $request->taxPoint,
            );
            $rule = $this->calculator->resolveRule($request->sellerRef, $request->taxPoint, $operationCategory);

            return new TaxSnapshot(
                snapshotRef: 'tax:rating:'.substr(hash('sha256', $request->inputDigest.'|'.$rule->evidenceDigest), 0, 24),
                kind: TaxSnapshotKind::Standard,
                mode: $rule->taxMode,
                jurisdiction: 'RU',
                taxCode: $rule->taxCode,
                rate: $rule->rateDecimal,
                effectiveDate: $rule->effectiveFrom,
                taxPoint: $request->taxPoint,
                noTaxReason: $rule->noTaxReason,
                resolver: 'edufy.ru_tax_policy',
                resolverVersion: $rule->policyVersion,
                inputDigest: $request->inputDigest,
                evidenceDigest: $rule->evidenceDigest,
            );
        }

        public function resolveCorrection(TaxCorrectionRequest $request): TaxCorrectionPolicySnapshot
        {
            if (DB::connection()->transactionLevel() > 0) {
                throw new LogicException('TaxSnapshotPort::resolveCorrection() must run outside SQL transaction.');
            }

            $original = $this->originalSnapshots->findAndVerify(
                sellerRef: $request->sellerRef,
                environment: $request->environment,
                originalTaxSnapshotRef: $request->originalTaxSnapshotRef,
                originalTaxSnapshotDigest: $request->originalTaxSnapshotDigest,
            );
            if (! hash_equals($original->snapshotDigest, $request->originalTaxSnapshotDigest)) {
                throw new RuntimeException(sprintf(
                    'Original tax snapshot digest mismatch for %s.',
                    $request->originalTaxSnapshotRef,
                ));
            }

            // Корректировка реализации по НК РФ применяется по ставке, действовавшей на дату исходной отгрузки (originalTaxPoint),
            // с категорией операции, восстановленной из замороженного исходного снимка.
            $rule = $this->calculator->resolveRule(
                $request->sellerRef,
                $request->originalTaxPoint,
                $original->operationCategory,
            );
            $selectedRate = new TaxSnapshot(
                snapshotRef: 'tax:corr:'.substr(hash('sha256', $request->inputDigest.'|'.$rule->evidenceDigest), 0, 24),
                kind: TaxSnapshotKind::Correction,
                mode: $rule->taxMode,
                jurisdiction: 'RU',
                taxCode: $rule->taxCode,
                rate: $rule->rateDecimal,
                effectiveDate: $rule->effectiveFrom,
                taxPoint: $request->originalTaxPoint,
                noTaxReason: $rule->noTaxReason,
                resolver: 'edufy.ru_tax_policy',
                resolverVersion: $rule->policyVersion,
                inputDigest: $request->inputDigest,
                evidenceDigest: $rule->evidenceDigest,
            );

            return new TaxCorrectionPolicySnapshot(
                policyRef: 'edufy.ru_tax_correction.original_tax_point',
                policyVersion: $rule->policyVersion,
                treatment: 'original_tax_point_rate',
                selectedRate: $selectedRate,
                effectiveFrom: $rule->effectiveFrom,
                effectiveTo: null,
                inputDigest: $request->inputDigest,
                outputDigest: hash('sha256', $request->inputDigest.'|'.$selectedRate->evidenceDigest),
                resolverVersion: $rule->policyVersion,
            );
        }
    }

    /**
     * SPI-адаптер №2 (Audit B #5; B2 #14, #15; B3 #9, #29): `Billium\Documents\Contracts\DocumentTaxSnapshotPort`.
     *
     * Исправления v4.0 (B3 #9):
     * - НИКОГДА не мутирует `$request->convention`! (`FinalizationStateReducer.php:139` жёстко отвергает
     *   снимок, чья конвенция отличается от конвенции черновика).
     * - Если `$request->convention === TaxConvention::NoneDeclared`: возвращает `TaxConvention::NoneDeclared`
     *   с `taxMinor = 0` и непустым `noTaxReason` ТОЛЬКО если ВСЕ строки освобождены от НДС (`rateBps === 0`);
     *   если хотя бы одна строка облагается НДС — бросает явный `InvalidDocumentDraftConventionException`!
     */
    final class EdufyDocumentTaxSnapshotAdapter implements DocumentTaxSnapshotPort
    {
        public function __construct(
            private readonly RussianTaxPolicyCalculator $calculator,
            private readonly DocumentTaxArithmetic $arithmetic,
            private readonly DocumentTaxBasisRepository $basisRepository,
        ) {}

        public function resolve(TaxSnapshotRequest $request): DocumentTaxSnapshot
        {
            if (DB::connection()->transactionLevel() > 0) {
                throw new LogicException('DocumentTaxSnapshotPort::resolve() must run outside SQL transaction.');
            }

            $basis = $this->basisRepository->findFrozenBasis($request);
            $taxPoint = $basis->frozenTaxPoint->setTimezone(new DateTimeZone('UTC'));

            /** @var list<TaxArithmeticLineInput> $arithmeticInputs */
            $arithmeticInputs = [];
            /** @var array<string, ResolvedRuTaxRule> $rulesByLine */
            $rulesByLine = [];
            $allZeroExempt = true;
            $firstNoTaxReason = null;

            foreach ($request->lines as $line) {
                $category = $basis->categoryForLine($line->lineRef, $line->componentRef);
                $rule = $this->calculator->resolveRule($request->sellerRef, $taxPoint, $category);
                $rulesByLine[$line->lineRef] = $rule;

                if ($rule->rateBps !== 0 || $rule->noTaxReason === null || trim($rule->noTaxReason) === '') {
                    $allZeroExempt = false;
                } elseif ($firstNoTaxReason === null) {
                    $firstNoTaxReason = $rule->noTaxReason;
                }

                $grossBasisMinor = $line->netMinor + $line->discountMinor;
                $arithmeticInputs[] = new TaxArithmeticLineInput(
                    lineRef: $line->lineRef,
                    amountDecimal: self::minorToDecimal($grossBasisMinor, $request->currencyExponent),
                    discountDecimal: self::minorToDecimal($line->discountMinor, $request->currencyExponent),
                    rateDecimal: $rule->rateDecimal,
                    taxCode: $rule->taxCode,
                );
            }

            // НИКОГДА не мутируем $request->convention (FinalizationStateReducer.php:139)!
            $effectiveConvention = $request->convention;
            if ($effectiveConvention === TaxConvention::NoneDeclared) {
                if (! $allZeroExempt || $firstNoTaxReason === null || trim($firstNoTaxReason) === '') {
                    throw new InvalidDocumentDraftConventionException(sprintf(
                        'Draft %s declares TaxConvention::NoneDeclared, but at least one line is VAT-taxable or lacks a statutory noTaxReason.',
                        $request->finalizationRef,
                    ));
                }
                $noTaxReason = $firstNoTaxReason;
            } else {
                $noTaxReason = null;
            }

            $calc = $this->arithmetic->calculate(
                lines: $arithmeticInputs,
                convention: $effectiveConvention,
                currency: $request->currency,
                roundingMode: $request->roundingMode,
                order: $request->discountTaxOrder,
                noTaxReason: $noTaxReason,
            );

            $lineSnapshots = [];
            $lineEvidenceDigests = [];
            foreach ($calc->lines as $calcLine) {
                $rule = $rulesByLine[$calcLine->lineRef];
                $lineEvidenceDigests[$calcLine->lineRef] = $rule->evidenceDigest;

                $lineSnapshots[] = new DocumentTaxLineSnapshot(
                    lineRef: $calcLine->lineRef,
                    taxCode: $rule->taxCode,
                    rateDecimal: $rule->rateDecimal,
                    netMinor: $calcLine->netMinor,
                    taxMinor: $calcLine->taxMinor,
                    grossMinor: $calcLine->grossMinor,
                );
            }

            ksort($lineEvidenceDigests, SORT_STRING);
            $aggregateEvidenceDigest = hash('sha256', json_encode([
                'basis_digest' => $request->basisDigest,
                'convention' => $effectiveConvention->value,
                'discount_tax_order' => $request->discountTaxOrder->value,
                'finalization_ref' => $request->finalizationRef,
                'finalization_revision' => $request->finalizationRevision,
                'lines' => $lineEvidenceDigests,
                'rounding_mode' => $request->roundingMode,
                'tax_point' => $taxPoint->format(DATE_ATOM),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return new DocumentTaxSnapshot(
                taxSnapshotRef: 'tax:doc:'.substr(hash('sha256', $request->inputDigest.'|'.$aggregateEvidenceDigest), 0, 24),
                taxPolicyVersion: 'ru-tax-2026.2',
                taxPoint: $taxPoint->format(DATE_ATOM),
                convention: $effectiveConvention,
                currency: $calc->currency,
                currencyExponent: $calc->currencyExponent,
                subtotalMinor: $calc->subtotalMinor,
                taxMinor: $calc->taxMinor,
                totalMinor: $calc->totalMinor,
                lines: $lineSnapshots,
                inputDigest: $request->inputDigest,
                evidenceDigest: $aggregateEvidenceDigest,
                resolver: 'edufy.ru_tax_policy',
                resolverVersion: 'ru-tax-2026.2',
                noTaxReason: $noTaxReason,
            );
        }

        private static function minorToDecimal(int $minor, int $exponent): string
        {
            if ($exponent === 0) {
                return (string) $minor;
            }
            $scalePow = bcpow('10', (string) $exponent, 0);

            return bcdiv((string) $minor, $scalePow, $exponent);
        }
    }
}

namespace Billing\Infrastructure\Billium\Payments {

    use Billium\Execution\Contracts\ProviderAbsenceVerifier;
    use Billium\Execution\Data\AbsenceCertificate;
    use Billium\Execution\Data\FrozenBinding;
    use DateTimeImmutable;
    use DateTimeZone;
    use Illuminate\Support\Facades\DB;
    use LogicException;
    use RuntimeException;

    /**
     * Эталон P5.3 (Audit B #22; B2 #16; B3 #29, #34):
     * `Billing\Infrastructure\Billium\Payments\YooKassaAbsenceVerifier`.
     *
     * Исправление v4.0 (B3 #34):
     * - Метки времени `coverageFrom`, `coverageThrough`, `expiresAt` сериализуются в UTC
     *   с ПОЛНОЙ микросекундной точностью `'Y-m-d\TH:i:s.u\Z'` (НИКОГДА `DATE_ATOM`!),
     *   поэтому `.100000Z` и `.900000Z` всегда дают разные подписи (соответствует точному
     *   сравнению `DateTimeImmutable` в `AbsenceCertificate.php:62`).
     */
    final class YooKassaAbsenceVerifier implements ProviderAbsenceVerifier
    {
        public const string UTC_MICROSECONDS_FORMAT = 'Y-m-d\TH:i:s.u\Z';

        public function __construct(
            private readonly string $trustedIssuerRef,
            private readonly string $verificationSecret,
        ) {}

        public function verify(AbsenceCertificate $certificate, FrozenBinding $binding): void
        {
            if (DB::connection()->transactionLevel() > 0) {
                throw new LogicException('ProviderAbsenceVerifier::verify() must execute at Tx0 (outside SQL transaction).');
            }

            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            if ($certificate->expiresAt <= $now) {
                throw new RuntimeException('AbsenceCertificate has expired: '.$certificate->certificateRef);
            }

            if ($certificate->issuerRef !== $this->trustedIssuerRef) {
                throw new RuntimeException('Untrusted AbsenceCertificate issuer: '.$certificate->issuerRef);
            }

            $expectedBinding = self::canonicalBindingArray($binding);
            $certificateBinding = self::canonicalBindingArray($certificate->binding);
            if ($certificateBinding !== $expectedBinding) {
                throw new RuntimeException('AbsenceCertificate binding mismatch against FrozenBinding.');
            }

            $canonicalPayload = self::canonicalSigningPayload($certificate, $binding);
            $expectedDigest = 'hmac-sha256:'.hash_hmac('sha256', $canonicalPayload, $this->verificationSecret);
            if (! hash_equals($expectedDigest, $certificate->signatureDigest)) {
                throw new RuntimeException('Invalid AbsenceCertificate signatureDigest.');
            }
        }

        public static function canonicalSigningPayload(AbsenceCertificate $certificate, FrozenBinding $binding): string
        {
            $utc = new DateTimeZone('UTC');
            $payload = [
                'binding' => self::canonicalBindingArray($binding),
                'certificate_ref' => $certificate->certificateRef,
                'closed_dispatch_manifest_digest' => $certificate->closedDispatchManifestDigest,
                'coverage_from' => $certificate->coverageFrom->setTimezone($utc)->format(self::UTC_MICROSECONDS_FORMAT),
                'coverage_through' => $certificate->coverageThrough->setTimezone($utc)->format(self::UTC_MICROSECONDS_FORMAT),
                'egress_fence_ref' => $certificate->egressFenceRef,
                'expires_at' => $certificate->expiresAt->setTimezone($utc)->format(self::UTC_MICROSECONDS_FORMAT),
                'issuer_ref' => $certificate->issuerRef,
                'provider_completeness_watermark' => $certificate->providerCompletenessWatermark,
                'provider_namespace' => $certificate->providerNamespace,
                'provider_reference' => $certificate->providerReference,
                'qualification_evidence_ref' => $certificate->qualificationEvidenceRef,
                'retirement_proof_digest' => $certificate->retirementProofDigest,
                'schema_version' => 'edufy.absence_cert.v1',
            ];

            return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        /** @return array<string, mixed> */
        private static function canonicalBindingArray(FrozenBinding $binding): array
        {
            $origin = null;
            if ($binding->origin !== null) {
                $origin = [
                    'authorization_ref' => $binding->origin->authorizationRef,
                    'basis_digest' => $binding->origin->basisDigest,
                    'business_intent_ref' => $binding->origin->businessIntentRef,
                    'execution_profile' => $binding->origin->executionProfile,
                    'operation_ref' => $binding->origin->operationRef,
                    'period_ref' => $binding->origin->periodRef,
                    'policy_version' => $binding->origin->policyVersion,
                    'routing_epoch' => $binding->origin->routingEpoch,
                    'scope' => [
                        'environment' => $binding->origin->scope->environment,
                        'installation_ref' => $binding->origin->scope->installationRef,
                        'intent_owner_namespace' => $binding->origin->scope->intentOwnerNamespace,
                        'seller_ref' => $binding->origin->scope->sellerRef,
                    ],
                    'source_context' => $binding->origin->sourceContext,
                ];
            }

            return [
                'business_intent_ref' => $binding->businessIntentRef,
                'canonicalization_version' => $binding->canonicalizationVersion,
                'capability_digest' => $binding->capabilityDigest,
                'collection_authorization_ref' => $binding->collectionAuthorizationRef,
                'driver_contract_version' => $binding->driverContractVersion,
                'driver_id' => $binding->driverId,
                'execution_profile' => $binding->executionProfile,
                'merchant_account_ref' => $binding->merchantAccountRef,
                'merchant_revision_ref' => $binding->merchantRevisionRef,
                'origin' => $origin,
                'root_operation_ref' => $binding->rootOperationRef,
                'scope' => [
                    'environment' => $binding->scope->environment,
                    'installation_ref' => $binding->scope->installationRef,
                    'intent_owner_namespace' => $binding->scope->intentOwnerNamespace,
                    'seller_ref' => $binding->scope->sellerRef,
                ],
                'semantic_digest' => $binding->semanticDigest,
                'source_context' => $binding->sourceContext,
                'source_order_ref' => $binding->sourceOrderRef,
            ];
        }
    }
}

namespace Billing\Infrastructure\Billium\Cutover {

    use Billium\Contracts\Contracts\Codec;
    use Billium\Contracts\Data\Envelopes\Capabilities;
    use Billing\Contracts\Cutover\BilliumCutoverDecision;
    use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
    use Billing\Contracts\Cutover\ExternalMoneyReconciliationReceipt;
    use InvalidArgumentException;
    use RuntimeException;

    /**
     * Явное исключение отклонения не-денежной валюты (`XCR`, `credit` и др.) на денежном cutover-порте (Audit B3 #10).
     */
    final class UnsupportedMonetaryCurrencyException extends InvalidArgumentException {}

    /**
     * Отдельная проверка готовности не-денежной единицы `credit` (scale 4) в `Billium::Contracts` (`2027-01`)
     * для Usage/Rating (Audit B3 #10). НЕ смешивается с денежным cutover `RUB` scale 2!
     */
    final class CreditUnitCapabilityCheck
    {
        public function __construct(
            private readonly string $expectedSpecRevision = '2027-01',
        ) {}

        public function verifyCreditUnitScale4(Capabilities $capabilities, int $expectedCreditScale = 4): void
        {
            if ($expectedCreditScale !== 4) {
                throw new InvalidArgumentException('Canonical AI credit unit requires scale === 4.');
            }
            if ($capabilities->specRevision !== $this->expectedSpecRevision) {
                throw new RuntimeException(sprintf(
                    'Billium specRevision mismatch for credit unit check: expected %s, got %s',
                    $this->expectedSpecRevision,
                    $capabilities->specRevision,
                ));
            }
            $supportedUnits = Codec::forRevision($capabilities->specRevision)->supportedUnits();
            if (! in_array('credit', $supportedUnits, true)) {
                throw new RuntimeException('Billium Codec does not support canonical unit=credit.');
            }
        }
    }

    /**
     * Проверка живой готовности каталога цен (`PriceVersion`) и Execution-контура Billium (B2 #17).
     */
    interface BilliumRuntimeReadinessProbe
    {
        public function assertCatalogAndExecutionReady(string $currency, int $precisionScale): void;
    }

    /**
     * Чтение реального финансового/провайдерного свидетельства из `Billium::Execution` / `Ledger` (B2 #17).
     */
    interface ExternalMoneyEvidenceReader
    {
        public function verifyOutcomeEvidence(
            string $accountId,
            string $reservationId,
            string $operationId,
            string $providerOutcome,
            int $amountMinor,
        ): string;
    }

    /**
     * Долговечный журнал денежной квалификации + атомарный курсор по аккаунту
     * (`commerce.bil_monetary_qualifications` + `commerce.bil_monetary_qualification_heads`, Audit B3 #10; Audit B4 #6):
     * - `bil_monetary_qualification_heads (account_id TEXT PRIMARY KEY, last_backfill_seq BIGINT NOT NULL CHECK (last_backfill_seq >= 0), updated_at TIMESTAMPTZ NOT NULL)`
     *   блокируется через `INSERT ... ON CONFLICT DO NOTHING` + `SELECT last_backfill_seq FROM bil_monetary_qualification_heads WHERE account_id = ? FOR UPDATE`
     *   внутри транзакции `transactWithAccountHeadLock()`.
     * - Под удерживаемой row-lock `FOR UPDATE` проверяется replay по `(account_id, backfill_seq)`, отклоняется
     *   любой `$backfillSeq <= $lastBackfillSeq` (`InvalidArgumentException('backfill_seq_regression')`), и
     *   атомарно вставляется запись в `bil_monetary_qualifications` + `UPDATE bil_monetary_qualification_heads SET last_backfill_seq = ?`!
     */
    interface MonetaryQualificationStore
    {
        /**
         * Открывает SQL-транзакцию, создаёт при необходимости строку курсора `bil_monetary_qualification_heads`
         * (`INSERT ... ON CONFLICT (account_id) DO NOTHING`), блокирует её через
         * `SELECT last_backfill_seq FROM bil_monetary_qualification_heads WHERE account_id = ? FOR UPDATE`,
         * передаёт текущий `$lastBackfillSeq` в `$callback` и фиксирует транзакцию.
         *
         * @template T
         *
         * @param  callable(int): T  $callback
         * @return T
         */
        public function transactWithAccountHeadLock(string $accountId, callable $callback): mixed;

        /**
         * Вызывается внутри `transactWithAccountHeadLock()` (под `FOR UPDATE` на `bil_monetary_qualification_heads`).
         *
         * @return array{reservation_id: string, usage_event_id: string, request_digest: string, decision: BilliumCutoverDecision}|null
         */
        public function findByAccountAndSeq(string $accountId, int $backfillSeq): ?array;

        /**
         * Вызывается внутри `transactWithAccountHeadLock()` (под `FOR UPDATE`):
         * атомарно вставляет строку в `bil_monetary_qualifications` И обновляет
         * `bil_monetary_qualification_heads SET last_backfill_seq = $backfillSeq, updated_at = now()`.
         */
        public function recordAndAdvanceHead(
            string $accountId,
            string $reservationId,
            string $usageEventId,
            int $backfillSeq,
            string $requestDigest,
            BilliumCutoverDecision $decision,
        ): void;
    }

    /**
     * Долговечный журнал сверки внешних денежных исходов (`bil_external_money_reconciliations`, B2 #17),
     * индексированный по `UNIQUE (account_id, reservation_id, operation_id)` с проверкой `input_digest`.
     */
    interface QualificationJournalStore
    {
        /** @return array{input_digest: string, receipt: ExternalMoneyReconciliationReceipt}|null */
        public function find(string $accountId, string $reservationId, string $operationId): ?array;

        public function record(string $accountId, string $reservationId, string $operationId, string $inputDigest, ExternalMoneyReconciliationReceipt $receipt): void;
    }

    /**
     * Эталон P5.4 (v6.0; Audit B #23; B2 #17; B3 #10, #29; B4 #6; B5 #6):
     * `Billing\Infrastructure\Billium\Cutover\BilliumQualifiedMoneyAdapter`.
     *
     * Исправления v6.0 (B5 #6):
     * - Денежная квалификация `qualifyAdapterParityAndUnits()` СТРОГО требует `currency === 'RUB'` и
     *   `precisionScale === 2` (отклоняет `'XCR'` / `'credit'` через `UnsupportedMonetaryCurrencyException`!;
     *   проверка единицы `credit` scale 4 вынесена в отдельный `CreditUnitCapabilityCheck`).
     * - **СНАЧАЛА** `transactWithAccountHeadLock($accountId, ...)` берет эксклюзивный `SELECT ... FOR UPDATE`
     *   на `commerce.bil_monetary_qualification_heads(account_id)` и проверяет уже сохранённую запись
     *   `(account_id, backfill_seq)` в `bil_monetary_qualifications` ДО любых мутабельных проверок готовности:
     *     1) если `(account_id, backfill_seq)` уже есть с тем же `request_digest` — немедленно возвращает
     *        сохранённый receipt с `replayed: true` ДАЖЕ если `expected_spec_revision`, `Capabilities` или
     *        живые readiness-проверки изменились после исходной квалификации (при расхождении digest -> конфликт)!
     *     2) если записи нет и `$backfillSeq <= $lastBackfillSeq` — атомарно отклоняет регрессию с
     *        `InvalidArgumentException('backfill_seq_regression')` даже под конкурентными вызовами;
     *     3) ТОЛЬКО для действительно новой квалификации (`$backfillSeq > $lastBackfillSeq`) выполняет живые
     *        проверки `Capabilities` / `expected_spec_revision` / `CreditUnitCapabilityCheck` /
     *        `BilliumRuntimeReadinessProbe`, затем атомарно вставляет запись в `bil_monetary_qualifications`
     *        и двигает `last_backfill_seq` под тем же `FOR UPDATE` lock!
     */
    final class BilliumQualifiedMoneyAdapter implements BilliumCutoverQualificationPort
    {
        public function __construct(
            private readonly Capabilities $capabilities,
            private readonly CreditUnitCapabilityCheck $creditUnitCheck,
            private readonly BilliumRuntimeReadinessProbe $readiness,
            private readonly MonetaryQualificationStore $monetaryQualifications,
            private readonly ExternalMoneyEvidenceReader $evidenceReader,
            private readonly QualificationJournalStore $journal,
            private readonly string $expectedSpecRevision = '2027-01',
        ) {}

        public function qualifyAdapterParityAndUnits(
            string $accountId,
            string $reservationId,
            string $usageEventId,
            int $amountMinor,
            string $currency,
            int $precisionScale,
            int $backfillSeq,
            bool $cutoverAdmitted = false,
        ): BilliumCutoverDecision {
            // 1. Строгий запрет не-денежных валют (включая 'XCR' / 'credit') на денежном cutover-порте (B3 #10).
            if ($currency !== 'RUB') {
                throw new UnsupportedMonetaryCurrencyException(sprintf(
                    'Monetary cutover strictly requires currency=RUB (got %s); AI credits (unit=credit, scale=4) are verified separately via CreditUnitCapabilityCheck.',
                    $currency,
                ));
            }
            if ($precisionScale !== 2) {
                throw new InvalidArgumentException('RUB monetary cutover strictly requires precisionScale === 2.');
            }
            if ($backfillSeq < 1) {
                throw new InvalidArgumentException('backfillSeq must be >= 1.');
            }

            $requestDigest = hash('sha256', json_encode([
                'account_id' => $accountId,
                'amount_minor' => $amountMinor,
                'backfill_seq' => $backfillSeq,
                'currency' => $currency,
                'cutover_admitted' => $cutoverAdmitted,
                'precision_scale' => $precisionScale,
                'reservation_id' => $reservationId,
                'usage_event_id' => $usageEventId,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            // 2. Атомарный переход курсора под SELECT ... FOR UPDATE на bil_monetary_qualification_heads(account_id) (Audit B4 #6; B5 #6):
            // СНАЧАЛА разрешаем существующий долговечный replay по `(account_id, backfill_seq)` ДО любых мутабельных
            // проверок `Capabilities` / `Codec` / `expected_spec_revision` / `readiness`!
            return $this->monetaryQualifications->transactWithAccountHeadLock(
                $accountId,
                function (int $lastBackfillSeq) use (
                    $accountId,
                    $reservationId,
                    $usageEventId,
                    $amountMinor,
                    $backfillSeq,
                    $cutoverAdmitted,
                    $requestDigest,
                ): BilliumCutoverDecision {
                    // 2a. Проверяем существующую запись (account_id, backfill_seq) ПЕРВЫМ ШАГОМ внутри lock (Audit B5 #6):
                    // идентичный replay всегда возвращает сохранённую квитанцию (`replayed: true`), даже если
                    // `expected_spec_revision` или живые `Capabilities` обновились после исходного коммита!
                    $existing = $this->monetaryQualifications->findByAccountAndSeq($accountId, $backfillSeq);
                    if ($existing !== null) {
                        if (
                            $existing['reservation_id'] !== $reservationId
                            || $existing['usage_event_id'] !== $usageEventId
                            || ! hash_equals($existing['request_digest'], $requestDigest)
                        ) {
                            throw new RuntimeException(sprintf(
                                'Monetary qualification idempotency conflict for account=%s backfillSeq=%d.',
                                $accountId,
                                $backfillSeq,
                            ));
                        }

                        $stored = $existing['decision'];

                        return new BilliumCutoverDecision(
                            qualified: $stored->qualified,
                            status: $stored->status,
                            accountId: $stored->accountId,
                            reservationId: $stored->reservationId,
                            usageEventId: $stored->usageEventId,
                            amountMinor: $stored->amountMinor,
                            currency: $stored->currency,
                            precisionScale: $stored->precisionScale,
                            backfillSeq: $stored->backfillSeq,
                            writerCustodyOwner: $stored->writerCustodyOwner,
                            cutoverAdmitted: $stored->cutoverAdmitted,
                            reason: $stored->reason,
                            replayed: true,
                            witnessKind: $stored->witnessKind,
                        );
                    }

                    // 2b. Атомарное отклонение регрессии backfill_seq относительно заблокированного last_backfill_seq.
                    if ($backfillSeq <= $lastBackfillSeq) {
                        throw new InvalidArgumentException(sprintf(
                            'backfill_seq_regression: backfillSeq=%d <= lastBackfillSeq=%d for account=%s.',
                            $backfillSeq,
                            $lastBackfillSeq,
                            $accountId,
                        ));
                    }

                    // 2c. Живые проверки Billium Capabilities, модулей, CreditUnitCapabilityCheck и готовности каталога/Execution
                    // выполняются ТОЛЬКО для действительно новой квалификации ($backfillSeq > $lastBackfillSeq, Audit B5 #6)!
                    if ($this->capabilities->specRevision !== $this->expectedSpecRevision) {
                        throw new RuntimeException(sprintf(
                            'Billium specRevision mismatch: expected %s, got %s',
                            $this->expectedSpecRevision,
                            $this->capabilities->specRevision,
                        ));
                    }
                    foreach (['platform', 'ledger', 'usage', 'rating', 'schedule', 'documents', 'execution', 'collection'] as $requiredModule) {
                        if (! in_array($requiredModule, $this->capabilities->enabledModules, true)) {
                            throw new RuntimeException('Required Billium module not enabled: '.$requiredModule);
                        }
                    }
                    $this->creditUnitCheck->verifyCreditUnitScale4($this->capabilities);
                    $this->readiness->assertCatalogAndExecutionReady('RUB', 2);

                    $decision = new BilliumCutoverDecision(
                        qualified: true,
                        status: 'qualified',
                        accountId: $accountId,
                        reservationId: $reservationId,
                        usageEventId: $usageEventId,
                        amountMinor: $amountMinor,
                        currency: 'RUB',
                        precisionScale: 2,
                        backfillSeq: $backfillSeq,
                        writerCustodyOwner: 'edufy.billing',
                        cutoverAdmitted: $cutoverAdmitted,
                        reason: null,
                        replayed: false,
                        witnessKind: 'billium_capabilities_codec_catalog_execution_'.$this->expectedSpecRevision,
                    );

                    // 2d. Атомарный INSERT в bil_monetary_qualifications + UPDATE bil_monetary_qualification_heads.
                    $this->monetaryQualifications->recordAndAdvanceHead(
                        $accountId,
                        $reservationId,
                        $usageEventId,
                        $backfillSeq,
                        $requestDigest,
                        $decision,
                    );

                    return $decision;
                },
            );
        }

        public function reconcileExternalMoneyOutcome(
            string $accountId,
            string $reservationId,
            string $operationId,
            string $providerOutcome,
            int $amountMinor,
            bool $cutoverAdmitted = false,
        ): ExternalMoneyReconciliationReceipt {
            if (! in_array($providerOutcome, ['succeeded', 'failed', 'unknown', 'reversed'], true)) {
                throw new InvalidArgumentException('Unknown providerOutcome: '.$providerOutcome);
            }

            $inputDigest = hash('sha256', json_encode([
                'account_id' => $accountId,
                'amount_minor' => $amountMinor,
                'cutover_admitted' => $cutoverAdmitted,
                'operation_id' => $operationId,
                'provider_outcome' => $providerOutcome,
                'reservation_id' => $reservationId,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            $existing = $this->journal->find($accountId, $reservationId, $operationId);
            if ($existing !== null) {
                if (! hash_equals($existing['input_digest'], $inputDigest)) {
                    throw new RuntimeException(sprintf(
                        'Idempotency conflict in reconcileExternalMoneyOutcome for operationId=%s.',
                        $operationId,
                    ));
                }

                $stored = $existing['receipt'];

                return new ExternalMoneyReconciliationReceipt(
                    status: $stored->status,
                    accountId: $stored->accountId,
                    reservationId: $stored->reservationId,
                    operationId: $stored->operationId,
                    providerOutcome: $stored->providerOutcome,
                    reservationState: $stored->reservationState,
                    amountMinor: $stored->amountMinor,
                    writerCustodyOwner: $stored->writerCustodyOwner,
                    cutoverAdmitted: $stored->cutoverAdmitted,
                    replayed: true,
                    reason: $stored->reason,
                    witnessKind: $stored->witnessKind,
                );
            }

            $evidenceRef = $this->evidenceReader->verifyOutcomeEvidence(
                accountId: $accountId,
                reservationId: $reservationId,
                operationId: $operationId,
                providerOutcome: $providerOutcome,
                amountMinor: $amountMinor,
            );

            $reservationState = match ($providerOutcome) {
                'succeeded' => 'captured',
                'failed', 'reversed' => 'released',
                'unknown' => 'pending_reconciliation',
            };

            $receipt = new ExternalMoneyReconciliationReceipt(
                status: $providerOutcome === 'unknown' ? 'pending_reconciliation' : 'reconciled',
                accountId: $accountId,
                reservationId: $reservationId,
                operationId: $operationId,
                providerOutcome: $providerOutcome,
                reservationState: $reservationState,
                amountMinor: $amountMinor,
                writerCustodyOwner: 'edufy.billing',
                cutoverAdmitted: $cutoverAdmitted,
                replayed: false,
                reason: null,
                witnessKind: 'billium_execution_reconciler:'.$evidenceRef,
            );

            $this->journal->record($accountId, $reservationId, $operationId, $inputDigest, $receipt);

            return $receipt;
        }
    }
}
