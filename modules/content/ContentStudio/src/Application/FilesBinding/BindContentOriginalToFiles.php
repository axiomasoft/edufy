<?php

declare(strict_types=1);

namespace ContentStudio\Application\FilesBinding;

use ContentStudio\Contracts\FilesBinding\ContentOriginalFilesBindingPort;
use ContentStudio\Contracts\FilesBinding\ContentOriginalFilesBindingReceipt;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class BindContentOriginalToFiles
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

    public function __construct(
        private ContentOriginalFilesBindingPort $port,
    ) {}

    /**
     * @param  array<string, mixed>  $command
     */
    public function bind(array $command): ContentOriginalFilesBindingReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Content original Files binding must not run inside an active SQL transaction.');
        }

        if (array_key_exists('scan_status', $command)) {
            throw new InvalidArgumentException('Retired Q05 scan_status cannot be used as original admission basis.');
        }

        $authority = (string) ($command['binding_authority'] ?? 'content_runtime');
        if ($authority !== 'content_runtime' || ($command['use_k2_execute'] ?? false) === true || in_array($authority, ['school_runtime', 'government_runtime'], true)) {
            throw new DomainException('content_runtime has no K2 EXECUTE grant and must not proxy original bindings through school or government credentials.');
        }

        if (($command['reviewer_authenticated'] ?? false) !== true) {
            throw new DomainException('Review metadata strings do not authenticate a legal reviewer; current authenticated authority is required.');
        }

        $sourceRevision = (int) ($command['source_revision'] ?? 0);
        $expectedSourceRevision = (int) ($command['expected_source_revision'] ?? $sourceRevision);
        if ($sourceRevision < 1 || $sourceRevision !== $expectedSourceRevision) {
            throw new DomainException('Source edition revision changed between prepare and binding decision; stale original binding refused.');
        }

        if (($command['rights_status'] ?? 'active') !== 'active' || (int) ($command['rights_revision'] ?? 0) < 1) {
            throw new DomainException('Active source-specific rights revision is required before original binding.');
        }

        if (trim((string) ($command['processing_policy_ref'] ?? '')) === '' || trim((string) ($command['processing_policy_revision'] ?? '')) === '') {
            throw new DomainException('Approved processing policy reference and revision are required before original binding.');
        }

        $sizeBytes = (int) ($command['size_bytes'] ?? 0);
        if ($sizeBytes < 1 || $sizeBytes > self::MAX_ORIGINAL_BYTES) {
            throw new InvalidArgumentException('Original material size_bytes must be between 1 and 33,554,432 bytes.');
        }

        $contentType = trim((string) ($command['content_type'] ?? ''));
        if (! in_array($contentType, self::ALLOWED_CONTENT_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported original content_type [{$contentType}].");
        }

        $sha256 = strtolower(trim((string) ($command['sha256'] ?? '')));
        if (preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw new InvalidArgumentException('Original material requires a valid 64-hex SHA-256 digest.');
        }

        $commerceCapture = (string) ($command['commerce_capture_status'] ?? 'not_required');
        if ($commerceCapture === 'unknown' && ($command['auto_release_or_publish_paid'] ?? false) === true) {
            throw new DomainException('Unknown Commerce capture must preserve reservation custody without automatic release, recapture, or paid publication (H10).');
        }

        return $this->port->bindOriginalToFiles($command + [
            'sha256' => $sha256,
            'binding_authority' => 'content_runtime',
        ]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function reconcile(array $query): ContentOriginalFilesBindingReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Content original Files reconciliation must not run inside an active SQL transaction.');
        }

        if (($query['current_authority_verified'] ?? false) !== true) {
            throw new DomainException('Current Content authority is required before disclosing original binding status.');
        }

        return $this->port->reconcileOriginalBinding($query);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{allowed: bool, mode: string, reason: string, source_revision: int, rights_revision: int, witness_kind: ?string}
     */
    public function checkVisibility(array $query): array
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Content Files visibility check must not run inside an active SQL transaction.');
        }

        return $this->port->checkOriginalAndSectionVisibility($query);
    }
}
