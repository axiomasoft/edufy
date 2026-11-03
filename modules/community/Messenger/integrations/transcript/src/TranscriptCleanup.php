<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Data\InvalidationReceipt;
use AgenTools\Chatom\Data\SourceInvalidation;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\Nodes\Shape;
use AgenToolsPlatform\Chatom\SdkCanonicalJson;
use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\PayloadHash;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Delivery\DeliveryRepository;
use AgenToolsPlatform\Postgres\Payloads\DerivedPayloadRepository;
use AgenToolsPlatform\Postgres\Payloads\EncryptedPayloadStore;
use AgenToolsPlatform\Postgres\Payloads\FileEncryptedPayloadStore;
use AgenToolsPlatform\Postgres\Payloads\PayloadDescriptor;
use AgenToolsPlatform\Postgres\Payloads\PayloadHandle;
use AgenToolsPlatform\Postgres\Payloads\PayloadPolicy;
use AgenToolsPlatform\Postgres\Payloads\PayloadRepository;
use AgenToolsPlatform\Postgres\Runtime\Connection;
use AgenToolsPlatform\Postgres\Runtime\ContextRevision;
use AgenToolsPlatform\Postgres\Runtime\RepositoryContext;
use Closure;
use DateTimeImmutable;
use PDO;
use Throwable;

/** One bounded host operation over native scan/purge/cleanup. No second worker, journal, read or key resolver.
 * @phpstan-import-type CleanupJob from TranscriptCleanupAuthority
 */
final readonly class TranscriptCleanup
{
    public function __construct(private PDO $pdo, private string $schema, private string $root,
        private string $storeRef, private TranscriptCleanupAuthority $authority) {}

    public function invalidate(SourceInvalidation $invalidation): InvalidationReceipt
    {
        $job = $this->authority->current();
        $school = substr($job['tenant'], strlen('school-'));
        $sourceRef = 'chatom:source:'.BridgeKeys::hash(['space' => $invalidation->space->value, 'source' => $invalidation->source->toArray()]);

        if ($invalidation->tenant !== 'school:'.$school || $invalidation->origin->value !== 'default'
            || $invalidation->space->value !== 'default' || $invalidation->source->channel === null
            || $job['session'] !== 'edufy:chatom:channel:'.$invalidation->source->channel || $job['source'] !== $sourceRef
            || $job['watermark'] !== $invalidation->watermark || $job['dependency'] !== $invalidation->dependency
            || $job['operation'] !== $invalidation->key() || $job['hash'] !== 'sha-256:'.$invalidation->hash()
            || $job['store'] !== $this->storeRef) {
            throw new BridgeFailure('INVALIDATION_PAYLOAD_CONFLICT');
        }
        // Current native closure is metadata authority for close only. It never grants a reader access.
        $native = resolve(SourceLifecycle::class);
        $assertClosed = static function () use ($native, $invalidation): void {
            $row = $native->rows($invalidation->origin)->where('source_key',
                $native->sourceKey($invalidation->tenant, $invalidation->space, $invalidation->source))->first();

            if ($row === null || $row->closed !== true || ! is_int($row->watermark) || $row->watermark < $invalidation->watermark) {
                throw new BridgeFailure('OWNER_INVALIDATION_UNAVAILABLE');
            }
        };
        $assertClosed();
        $tenant = new TenantId($job['tenant']);
        $context = ExecutionContext::fromHost($this->authority, new SessionId($tenant, $job['session']),
            $job['payloads'][0]['purpose'], new Correlation('edufy:chatom:cleanup', $job['operation']));
        $revisions = new class implements ContextRevision
        {
            public function current(ExecutionContext $context, Ref $snapshot): int
            {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
        };
        $environment = new RepositoryContext(new Connection($this->pdo, $this->schema), new CanonicalHasher(new SdkCanonicalJson), $this->authority, $revisions);
        $delivery = new DeliveryRepository($environment, function (ExecutionContext $c, Ref $source, string $operation) use ($job, $assertClosed): void {
            if ($operation !== 'close' || $source->value !== $job['source'] || $this->authority->current() !== $job) {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
            $assertClosed();
        });
        $delivery->closeSource($context, new Ref($tenant, $job['source']), $job['watermark'],
            'source:'.$job['operation'], new PayloadHash($job['hash']));

        if ($job['dependency'] === 'source') {
            return new InvalidationReceipt($invalidation->key(), $invalidation->hash(), $invalidation->watermark,
                true, true, 'owner:source:'.$invalidation->key());
        }
        // The exact owner-authorized inventory is bounded to 1000, matching the native scan bound.
        // Visit every live member so a held first page cannot starve later eligible copies.
        $result = $this->execute(count($job['payloads']));

        return new InvalidationReceipt($invalidation->key(), $invalidation->hash(), $invalidation->watermark,
            true, ! $result['pending'], $result['receipt'] ?? 'owner:pending:'.$invalidation->key());
    }

    /** @return array{receipt:?string,pending:bool,after:?string,blocked:list<string>} */
    public function execute(int $limit = 100, ?string $after = null): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new ContractViolation(ErrorCode::InvalidInput);
        }
        $job = $this->authority->current();

        if ($job['store'] !== $this->storeRef || ! in_array($job['dependency'], ['context', 'temporary-payloads'], true)) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }
        $db = new Connection($this->pdo, $this->schema);
        $tenant = new TenantId($job['tenant']);
        $session = new SessionId($tenant, $job['session']);
        $source = new Ref($tenant, $job['source']);
        $context = fn (string $purpose): ExecutionContext => ExecutionContext::fromHost($this->authority, $session,
            $purpose, new Correlation('edufy:chatom:cleanup', $job['operation']));
        $revisions = new class implements ContextRevision
        {
            public function current(ExecutionContext $context, Ref $snapshot): int
            {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
        };
        $environment = new RepositoryContext($db, new CanonicalHasher(new SdkCanonicalJson), $this->authority, $revisions);
        $check = function () use ($db, $job): void {
            if ($this->authority->current() !== $job || BridgeKeys::hash($this->inventory($db, $job)) !== BridgeKeys::hash($this->expected($job))) {
                throw new ContractViolation(ErrorCode::StaleContext);
            }
            $fence = $db->row('SELECT closed,watermark FROM '.$db->table('source_fences').' WHERE tenant_id=:tenant AND id=:source',
                ['tenant' => $job['tenant'], 'source' => $job['source']]);

            if ($fence === null || $fence['closed'] !== true || $fence['watermark'] < $job['watermark']) {
                throw new ContractViolation(ErrorCode::StaleContext);
            }
        };
        $check();
        $authorizePayload = static function (ExecutionContext $context, PayloadDescriptor $payload, string $operation) use ($job, $check): Ref {
            if ($operation !== 'purge') {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
            $check();
            foreach ($job['payloads'] as $expected) {
                if ($expected['id'] === $payload->ref->value && $expected['hash'] === $payload->contentHash->value
                    && $expected['classification'] === $payload->classification && $expected['purpose'] === $payload->purpose) {
                    $expectedRetention = new DateTimeImmutable($expected['retention_until']);
                    $payloadRetention = new DateTimeImmutable($payload->retentionUntil->value);
                    if ($expectedRetention->format('U.u') === $payloadRetention->format('U.u')) {
                        return $context->identity->authorizationRef;
                    }
                }
            }

            throw new ContractViolation(ErrorCode::AccessDenied);
        };
        $policy = new class($authorizePayload) implements PayloadPolicy
        {
            /** @param Closure(ExecutionContext,PayloadDescriptor,string):Ref $authorize */
            public function __construct(private Closure $authorize) {}

            public function authorize(ExecutionContext $context, PayloadDescriptor $payload, string $operation): Ref
            {
                return ($this->authorize)($context, $payload, $operation);
            }
        };
        $disk = new FileEncryptedPayloadStore($this->root, static function (): never {
            throw new ContractViolation(ErrorCode::AccessDenied); // Cleanup never resolves a decryption key.
        });
        $store = new class($disk, $check) implements EncryptedPayloadStore
        {
            /** @param Closure():void $check */
            public function __construct(private FileEncryptedPayloadStore $disk, private Closure $check) {}

            public function read(ExecutionContext $context, PayloadHandle $handle): string
            {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }

            public function supportsIdempotentPurge(): bool
            {
                return $this->disk->supportsIdempotentPurge();
            }

            public function purge(ExecutionContext $context, PayloadHandle $handle, string $operationKey): void
            {
                // Native purge_pending is committed now: new materializations/holds
                // cannot enter. Check the exact copy set again before irreversible IO.
                ($this->check)();
                $this->disk->purge($context, $handle, $operationKey);
            }

            public function reset(): void
            {
                $this->disk->reset();
            }
        };
        $payloads = new PayloadRepository($environment, $policy, $store);
        $derived = new DerivedPayloadRepository($environment, $payloads, static function (ExecutionContext $c, Ref $ref, string $operation) use ($source, $check): void {
            if ($operation !== 'cleanup' || $ref->value !== $source->value) {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
            $check();
        });
        $payloadMap = array_column($job['payloads'], null, 'id');
        $control = $context($job['payloads'][0]['purpose']);
        // Reserve the native key/hash/watermark before any physical purge. Start at
        // the end of this exact inventory because the following bounded pass must
        // select each payload's original purpose. The native global remaining-count
        // check keeps the receipt pending until every registered copy is gone.
        $ids = array_keys($payloadMap);
        sort($ids, SORT_STRING);

        try {
            $receipt = $derived->cleanup($control, $source, $job['dependency'], $job['watermark'],
                $job['operation'], new PayloadHash($job['hash']), 1, $ids[count($ids) - 1]);

            return ['receipt' => $receipt->value, 'pending' => false, 'after' => $after, 'blocked' => []];
        } catch (ContractViolation $error) {
            if ($error->errorCode !== ErrorCode::ManualResolutionRequired) {
                throw $error;
            }
        }
        $blocked = [];
        foreach ($derived->scan($control, $source, $job['dependency'], $limit, $after) as $ref) {
            $after = $ref->value;

            try {
                $payloads->purge($context($payloadMap[$ref->value]['purpose']), $ref);
            } catch (Throwable) {
                $blocked[] = $ref->value; // Preserve native hold/unresolved/unknown custody; revisit on the next bounded pass.
            }
        }
        $check();

        if ($derived->scan($control, $source, $job['dependency'], 1) !== []) {
            return ['receipt' => null, 'pending' => true, 'after' => $after, 'blocked' => $blocked];
        }
        $receipt = $derived->cleanup($control, $source, $job['dependency'], $job['watermark'],
            $job['operation'], new PayloadHash($job['hash']), $limit);

        return ['receipt' => $receipt->value, 'pending' => false, 'after' => $after, 'blocked' => []];
    }

    /** Current registered copy inventory only. No payload read/decrypt; purged rows retain immutable identity.
     * @param CleanupJob $job
     * @return array<string,array<string,mixed>> */
    private function inventory(Connection $db, array $job): array
    {
        $rows = $db->execute('SELECT p.* FROM '.$db->table('derived_payloads').' d JOIN '.$db->table('payload_refs').' p
            ON p.tenant_id=d.tenant_id AND p.id=d.payload_id WHERE d.tenant_id=:tenant AND d.session_id=:session
            AND d.source_ref=:source AND d.dependency=:dependency ORDER BY p.id',
            ['tenant' => $job['tenant'], 'session' => $job['session'], 'source' => $job['source'], 'dependency' => $job['dependency']])->fetchAll(PDO::FETCH_ASSOC);
        $result = [];
        foreach ($rows as $row) {
            $row = Shape::record($row);
            $id = Connection::text($row, 'id');
            $copies = $db->execute('SELECT id,encrypted_ref,encryption_key_ref FROM '.$db->table('payload_materializations').'
                WHERE tenant_id=:tenant AND payload_id=:payload ORDER BY id', ['tenant' => $job['tenant'], 'payload' => $id])->fetchAll(PDO::FETCH_ASSOC);
            $copyHash = BridgeKeys::hash(['primary' => [$row['encrypted_ref'], $row['encryption_key_ref']], 'copies' => $copies]);

            if ($row['purged_at'] !== null) {
                $matches = array_column($job['payloads'], null, 'id');
                $copyHash = $matches[$id]['copies_hash'] ?? ''; // Native tombstone proves deletion, never a new copy grant.
            }
            $retainedUntil = new DateTimeImmutable(Connection::text($row, 'retention_until'));
            $result[$id] = ['id' => $id, 'hash' => 'sha-256:'.Connection::text($row, 'content_hash'),
                'classification' => Connection::text($row, 'classification'), 'purpose' => Connection::text($row, 'purpose'),
                'retention_until' => $retainedUntil->format('U.u'), 'copies_hash' => $copyHash];
        }

        return $result;
    }

    /** @param CleanupJob $job
     * @return array<string,array<string,mixed>> */
    private function expected(array $job): array
    {
        $result = [];
        foreach ($job['payloads'] as $payload) {
            $retainedUntil = new DateTimeImmutable($payload['retention_until']);
            $payload['retention_until'] = $retainedUntil->format('U.u');
            $result[$payload['id']] = $payload;
        }
        ksort($result, SORT_STRING);

        return $result;
    }
}
