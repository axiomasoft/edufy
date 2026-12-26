<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Documents;

use Billing\Domain\Tax\StatutoryRetentionCalculator;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Documents\Contracts\DocumentStorage;
use Billium\Documents\Data\ReadBlobGrantRequest;
use Billium\Documents\Data\StoredBlob;
use Billium\Documents\Data\StoreRenderBlob;
use Billium\Documents\Data\TemporaryBlobGrant;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Edufy\Wire\Client\CallContext;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use stdClass;

final readonly class VaulterDocumentStorage implements DocumentStorage
{
    private const string PROFILE = 'billing-legal-docs';

    private const int INLINE_LIMIT = 15_728_640;

    private const int MAX_BYTES = 524_288_000;

    private const string HOLD_REASON = 'statutory_accounting_402fz';

    public function __construct(
        private DocumentRenderBindingStore $bindings,
        private HttpDocumentVaultClient $vault,
        private StatutoryRetentionCalculator $retention,
        private CallerContext $callers,
    ) {}

    public function store(StoreRenderBlob $command): StoredBlob
    {
        DocumentRenderBindingStore::assertOutsideTransaction();
        $this->authorize($command->sellerRef, $command->environment);
        $meta = $this->bindings->find($command->sellerRef, $command->environment, $command->uploadKey);
        $digest = str_starts_with($command->outputDigest, 'sha256:')
            ? substr($command->outputDigest, 7) : $command->outputDigest;
        $size = strlen($command->bytes);
        if ($command->contentType !== 'application/pdf' || $size < 1 || $size > self::MAX_BYTES
            || ! hash_equals($meta->output_digest, $command->outputDigest)
            || ! hash_equals($digest, hash('sha256', $command->bytes))) {
            throw new DomainException('Rendered bytes do not match the frozen PDF binding');
        }

        $year = (int) $meta->reporting_year;
        $category = $meta->document_category;
        $archive = config('edufy-billing-host.documents.archive_policy_until');
        $minimum = $this->retention->until($category, $year,
            (int) config('edufy-billing-host.documents.statutory_retention_years_after_reporting_year.'.$category, 5),
            is_string($archive) ? new DateTimeImmutable($archive) : null,
            $meta->extended_hold_until === null ? null : new DateTimeImmutable($meta->extended_hold_until),
            $command->retentionPinnedUntil);
        $storedUntil = $this->bindings->retain($command->sellerRef, $command->environment, $command->uploadKey, self::timestamp($minimum));
        $until = new DateTimeImmutable($storedUntil);
        $filename = $meta->document_number.'-'.substr(hash('sha256', $command->uploadKey), 0, 16).'.pdf';
        $properties = [
            'seller_ref' => $command->sellerRef,
            'environment' => $command->environment,
            'owner_ref' => $meta->billing_account_ref,
            'billing_account_ref' => $meta->billing_account_ref,
            'legal_document_ref' => $meta->legal_document_ref,
            'document_number' => $meta->document_number,
            'reporting_period_end' => $meta->reporting_period_end,
            'reporting_year' => (string) $year,
            'issued_at' => self::timestamp(new DateTimeImmutable($meta->issued_at)),
            'upload_key' => $command->uploadKey,
        ];
        $payload = [
            'drive_profile' => self::PROFILE,
            'folder_path' => '/'.$command->environment.'/'.$year.'/'.$category,
            'filename' => $filename,
            'content_type' => $command->contentType,
            'document_category' => $category,
            'reporting_year' => $year,
            'legal_hold' => ['reason' => self::HOLD_REASON, 'requested_until' => self::timestamp($until)],
            'properties' => array_map(strval(...), $properties),
            'expected_sha256' => $digest,
        ];
        $credential = $this->credential();
        $correlation = CallContext::uuid();
        if ($size <= self::INLINE_LIMIT) {
            $payload['content_base64'] = base64_encode($command->bytes);
        } else {
            $stagedId = $meta->staged_upload_id;
            if ($stagedId === null) {
                $stagedId = $this->vault->upload([
                    'drive_profile' => self::PROFILE,
                    'owner_ref' => $meta->billing_account_ref,
                    'filename' => $filename,
                    'content_type' => $command->contentType,
                    'total_size_bytes' => $size,
                    'expected_sha256' => $digest,
                ], $command->bytes, $this->context($meta, 'documents.uploads.init', self::childId($meta, 'stage'), $correlation, $credential));
                $this->bindings->stage($command->sellerRef, $command->environment, $command->uploadKey, $stagedId);
            }
            $payload['staged_upload_id'] = $stagedId;
        }

        $result = $this->vault->call('files.documents.store_immutable', $payload,
            $this->context($meta, 'documents.store_immutable', $meta->operation_id, $correlation, $credential));
        $stored = HttpDocumentVaultClient::result($result);
        $blobRef = 'vaulter:'.($stored['node_id'] ?? '').':'.($stored['revision_id'] ?? '').':'.($stored['blob_ref'] ?? '');
        self::parseBlob($blobRef);
        if (($stored['sha256'] ?? null) !== $digest || ($stored['size_bytes'] ?? null) !== $size) {
            throw new DomainException('Files returned a different immutable document');
        }
        // The store call applies the hold atomically. A later policy extension gets its own replayable operation.
        $effective = $this->holdIfNeeded($meta, $stored, $minimum, $correlation, $credential);
        $this->bindings->extendRetention($command->sellerRef, $command->environment, $command->uploadKey, self::timestamp($effective));
        $this->bindings->attach($command->sellerRef, $command->environment, $command->uploadKey, $blobRef);

        return new StoredBlob($blobRef, $command->outputDigest, $command->contentType, $size, $result->replayed);
    }

    public function issueReadGrant(ReadBlobGrantRequest $request): TemporaryBlobGrant
    {
        DocumentRenderBindingStore::assertOutsideTransaction();
        $actor = $this->authorize($request->sellerRef, $request->environment);
        $requestedActor = str_starts_with($request->actorRef, 'actor:') ? substr($request->actorRef, 6) : $request->actorRef;
        if (! Str::isUuid($requestedActor) || $actor !== $requestedActor || $request->ttlSeconds < 1 || $request->ttlSeconds > 300) {
            throw new DomainException('Invalid document read actor or TTL');
        }
        [$nodeId, $revisionId, $innerBlobRef] = self::parseBlob($request->blobRef);
        $meta = $this->bindings->findBlob($request->sellerRef, $request->environment, $request->blobRef)
            ?? throw new DomainException('Document blob is outside the requested seller or environment');
        $ttl = min($request->ttlSeconds, max(1, (int) config('edufy-billing-host.documents.read_grant_max_ttl_seconds', 120)));
        $requestedAt = new DateTimeImmutable;
        $result = $this->vault->call('files.documents.issue_read_grant', [
            'node_id' => $nodeId,
            'revision_id' => $revisionId,
            'blob_ref' => $innerBlobRef,
            'actor_id' => $actor,
            'ttl_seconds' => $ttl,
            'purpose' => 'billing_legal_document',
        ], $this->context($meta, 'documents.issue_read_grant', CallContext::uuid(), CallContext::uuid(), $this->credential()));
        $grant = HttpDocumentVaultClient::result($result);
        $stream = $grant['stream_url'] ?? null;
        if (($grant['node_id'] ?? null) !== $nodeId || ($grant['revision_id'] ?? null) !== $revisionId
            || ($grant['blob_ref'] ?? null) !== $innerBlobRef || ! is_string($stream) || ! filter_var($stream, FILTER_VALIDATE_URL)
            || ! in_array(parse_url($stream, PHP_URL_SCHEME), ['https', 'http'], true) || ! is_string($grant['expires_at'] ?? null)) {
            throw new DomainException('Files did not return a valid document stream grant');
        }

        $expiresAt = new DateTimeImmutable($grant['expires_at']);
        $latest = (new DateTimeImmutable)->modify('+'.$ttl.' seconds');
        if ($expiresAt <= $requestedAt || $expiresAt > $latest) {
            throw new DomainException('Files returned a grant outside the requested TTL');
        }

        return new TemporaryBlobGrant($request->blobRef, $stream, $expiresAt);
    }

    public function deleteOrphan(string $sellerRef, string $environment, string $blobRef): bool
    {
        DocumentRenderBindingStore::assertOutsideTransaction();
        $this->authorize($sellerRef, $environment);
        self::parseBlob($blobRef);

        // Files owns immutable custody and purge eligibility, including holds on ancestor folders.
        return false;
    }

    private function holdIfNeeded(stdClass $meta, array $stored, DateTimeImmutable $minimum, string $correlation, string $credential): DateTimeImmutable
    {
        $hold = isset($stored['effective_hold_until']) ? new DateTimeImmutable($stored['effective_hold_until']) : null;
        if ($hold !== null && $hold >= $minimum) {
            return $hold;
        }
        $until = self::timestamp($minimum);
        $result = $this->vault->call('files.documents.apply_legal_hold', [
            'drive_id' => $stored['drive_id'],
            'target_kind' => 'revision',
            'target_id' => $stored['revision_id'],
            'reason' => self::HOLD_REASON,
            'document_category' => $meta->document_category,
            'reporting_year' => (int) $meta->reporting_year,
            'requested_until' => $until,
        ], $this->context($meta, 'documents.apply_legal_hold', self::childId($meta, 'hold:'.$until), $correlation, $credential));
        $holdResult = HttpDocumentVaultClient::result($result);
        $effective = isset($holdResult['effective_hold_until']) ? new DateTimeImmutable($holdResult['effective_hold_until']) : null;
        if ($effective === null || $effective < $minimum) {
            throw new DomainException('Files did not confirm the requested legal hold');
        }

        return $effective;
    }

    private function authorize(string $seller, string $environment): string
    {
        $caller = $this->callers->current();
        if ($caller->sellerRef !== $seller || $caller->environment !== $environment || ! in_array($environment, ['test', 'live'], true)) {
            throw new DomainException('Document vault caller scope mismatch');
        }

        return str_starts_with($caller->actorRef, 'actor:') ? substr($caller->actorRef, 6) : $caller->actorRef;
    }

    private function credential(): string
    {
        $credential = app()->runningInConsole() ? getenv('COMMERCE_FILES_ACTOR_CREDENTIAL') : request()->header('X-Actor-Credential');
        if (! is_string($credential) || trim($credential) === '') {
            throw new DomainException('Files audience actor credential is required');
        }

        return $credential;
    }

    private function context(stdClass $meta, string $purpose, string $operation, string $correlation, string $credential): CallContext
    {
        return new CallContext($operation, $correlation, [
            'type' => $meta->scope_type,
            'owner' => 'files',
            'id' => $meta->scope_id,
            'purpose' => $purpose.'.'.$meta->environment,
        ], $credential);
    }

    private static function childId(stdClass $meta, string $purpose): string
    {
        return (string) Uuid::uuid5(Uuid::NAMESPACE_URL, $meta->operation_id.':'.$purpose);
    }

    private static function parseBlob(string $blob): array
    {
        $parts = explode(':', $blob);
        if (count($parts) !== 5 || $parts[0] !== 'vaulter' || $parts[3] !== 'vaulter'
            || ! Str::isUuid($parts[1]) || ! Str::isUuid($parts[2]) || ! Str::isUuid($parts[4])) {
            throw new DomainException('Invalid composite Vaulter blob reference');
        }

        return [$parts[1], $parts[2], 'vaulter:'.$parts[4]];
    }

    private static function timestamp(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
