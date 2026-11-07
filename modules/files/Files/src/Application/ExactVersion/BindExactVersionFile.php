<?php

declare(strict_types=1);

namespace Files\Application\ExactVersion;

use DomainException;
use Files\Contracts\ExactVersion\ExactVersionBindingPort;
use Files\Contracts\ExactVersion\ExactVersionExportReceipt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class BindExactVersionFile
{
    public const int MAX_BYTES = 33_554_432;

    /** @var list<string> */
    public const array ALLOWED_CONTENT_TYPES = [
        'application/pdf',
        'text/csv',
        'application/epub+zip',
        'text/plain',
        'text/markdown',
        'image/png',
        'image/jpeg',
    ];

    public function __construct(
        private ExactVersionBindingPort $port,
    ) {}

    /**
     * @param  array<string, mixed>  $command
     */
    public function execute(array $command): ExactVersionExportReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Files exact-version binding must not run inside an active SQL transaction.');
        }

        if (array_key_exists('scan_status', $command)) {
            throw new InvalidArgumentException('Retired Q05 scan_status cannot be used as file safety or admission receipt.');
        }

        $operationId = trim((string) ($command['operation_id'] ?? ''));
        $callerService = trim((string) ($command['caller_service'] ?? ''));
        $ownerService = trim((string) ($command['owner_service'] ?? ''));
        $objectType = trim((string) ($command['object_type'] ?? ''));
        $objectId = trim((string) ($command['object_id'] ?? ''));
        $fileId = trim((string) ($command['file_id'] ?? ''));
        $fileVersionId = trim((string) ($command['file_version_id'] ?? $fileId));
        $versionNumber = (int) ($command['version_number'] ?? 0);
        $expectedRevision = (int) ($command['expected_object_revision'] ?? 0);
        $sha256 = strtolower(trim((string) ($command['sha256'] ?? '')));
        $sizeBytes = (int) ($command['size_bytes'] ?? 0);
        $contentType = trim((string) ($command['content_type'] ?? ''));
        $bindingMechanism = trim((string) ($command['binding_mechanism'] ?? ''));

        if ($operationId === '' || $objectId === '' || $fileId === '' || $fileVersionId === '') {
            throw new InvalidArgumentException('Exact-version binding requires operation_id, object_id, file_id, and file_version_id.');
        }

        if ($versionNumber < 1 || $expectedRevision < 1) {
            throw new InvalidArgumentException('version_number and expected_object_revision must be positive integers.');
        }

        if (preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw new InvalidArgumentException('Exact-version binding requires a lowercase 64-hex SHA-256 digest.');
        }

        if ($sizeBytes < 1 || $sizeBytes > self::MAX_BYTES) {
            throw new InvalidArgumentException('File size_bytes must be between 1 and 33,554,432 bytes (32 MiB ceiling).');
        }

        if (! in_array($contentType, self::ALLOWED_CONTENT_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported content_type [{$contentType}].");
        }

        $sampleBytes = (string) ($command['sample_bytes'] ?? '');
        if ($sampleBytes !== '') {
            if (str_contains(strtolower($sampleBytes), '<script') || str_starts_with($sampleBytes, 'MZ')) {
                throw new DomainException('Spoofed or executable payload rejected by byte-safety inspection.');
            }
            if ($contentType === 'application/pdf' && ! str_starts_with($sampleBytes, '%PDF-')) {
                throw new DomainException('Declared application/pdf payload failed PDF magic-header byte inspection.');
            }
        }

        if (($command['intent_expired'] ?? false) === true && ($command['bytes_accepted'] ?? false) !== true) {
            throw new DomainException('Expired unaccepted upload intent cannot be bound or renewed.');
        }

        $this->validateConsumerBoundary($callerService, $ownerService, $objectType, $bindingMechanism, $command);

        return $this->port->bindExactVersion($command + [
            'sha256' => $sha256,
            'file_version_id' => $fileVersionId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $command
     */
    private function validateConsumerBoundary(
        string $callerService,
        string $ownerService,
        string $objectType,
        string $bindingMechanism,
        array $command,
    ): void {
        if ($objectType === 'school_class_term_attendance_version') {
            if ($callerService !== 'school' || $ownerService !== 'school' || $bindingMechanism !== 'k2_atomic') {
                throw new DomainException('School report version binding requires school caller/owner and k2_atomic binding mechanism.');
            }
            if (($command['export_confirmed'] ?? false) !== true || ($command['confirmable'] ?? true) === false) {
                throw new DomainException('Diagnostic or unconfirmed school report preview cannot be exported to Files.');
            }
            foreach (['document_hash', 'source_hash', 'audience_hash', 'renderer_version'] as $requiredKey) {
                if (trim((string) ($command[$requiredKey] ?? '')) === '') {
                    throw new InvalidArgumentException("School report binding requires [{$requiredKey}].");
                }
            }
            if ($command['content_type'] !== 'application/pdf') {
                throw new InvalidArgumentException('School report export v1 requires application/pdf media type.');
            }

            return;
        }

        if ($objectType === 'contingent_export') {
            if ($callerService !== 'government' || $ownerService !== 'government' || $bindingMechanism !== 'direct_attach') {
                throw new DomainException('Contingent export binding requires government caller/owner and direct_attach mechanism.');
            }
            if (($command['purpose'] ?? '') !== 'government.contingent_export') {
                throw new DomainException('Contingent export requires purpose=government.contingent_export.');
            }
            if (trim((string) ($command['frozen_basis_hash'] ?? '')) === '') {
                throw new DomainException('Contingent export requires frozen_basis_hash.');
            }

            return;
        }

        if ($objectType === 'kb_material_original') {
            if ($callerService !== 'content' || $ownerService !== 'content') {
                throw new DomainException('Content original binding requires content caller/owner.');
            }
            if ($bindingMechanism === 'k2_atomic' || ($command['db_role'] ?? 'content_runtime') !== 'content_runtime') {
                throw new DomainException('content_runtime has no K2 EXECUTE grant and cannot borrow school/government K2 identity.');
            }
            if ($bindingMechanism !== 'content_appointed_callback') {
                throw new DomainException('Content original binding requires content_appointed_callback mechanism.');
            }
            if ((int) ($command['rights_revision'] ?? 0) < 1 || trim((string) ($command['processing_policy_ref'] ?? '')) === '') {
                throw new DomainException('Content original binding requires active rights_revision and processing_policy_ref.');
            }

            return;
        }

        throw new DomainException("Unregistered exact-version object_type [{$objectType}].");
    }
}
