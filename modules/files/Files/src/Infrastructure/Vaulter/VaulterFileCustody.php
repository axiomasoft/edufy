<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use DomainException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\Content\ImmutableContentIdentity;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\ValueObjects\Operations\ScopeRef;

/** Internal CAS custody only; Files continues to own att_* versions, authorization and K2. */
final readonly class VaulterFileCustody
{
    public function __construct(private Sha256ContentStore $store, private string $disk) {}

    /** The owner supplies Vaulter's canonical tenant/digest key; the digest is also the opaque blob id. */
    public function stageAndVerifyBytes(string $bytes, string $expectedSha256, string $scopeId, string $storageKey): ImmutableContentIdentity
    {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('File bytes must be staged outside a SQL transaction.');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $expectedSha256) !== 1) {
            throw new DomainException('Expected SHA-256 must be a lowercase hex digest.');
        }

        $scope = new ScopeRef(kind: 'tenant', id: $scopeId);
        $blobScope = BlobScope::tenant($scope->id);
        if ($storageKey !== $this->store->keyFor($blobScope, $expectedSha256)) {
            throw new DomainException('Storage key must be the canonical tenant CAS key.');
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to open the file bytes stream.');
        }
        $staged = null;

        try {
            if (fwrite($stream, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Unable to stage all file bytes.');
            }
            $staged = $this->store->stage($stream);
            if (! hash_equals($expectedSha256, $staged->sha256()) || $staged->sizeBytes() !== strlen($bytes)) {
                throw new DomainException('Staged file bytes do not match the expected SHA-256 and size.');
            }

            $this->store->promote($staged, $storageKey, $this->disk);
            // promote() can reuse an existing object. Verify it before issuing an immutable identity.
            $stored = $this->store->get($storageKey, $this->disk);
            if (! is_resource($stored)) {
                throw new RuntimeException('Unable to read the promoted file bytes.');
            }
            try {
                $hash = hash_init('sha256');
                $size = hash_update_stream($hash, $stored);
                $sha256 = hash_final($hash);
            } finally {
                fclose($stored);
            }
            if (! hash_equals($expectedSha256, $sha256) || $size !== $staged->sizeBytes()) {
                throw new DomainException('Stored file bytes do not match the verified SHA-256 and size.');
            }

            return new ImmutableContentIdentity(
                blobId: $staged->sha256(), scopeKey: $blobScope->key(), disk: $this->disk,
                storageKey: $storageKey, storageVersion: null, sha256: $staged->sha256(), size: $staged->sizeBytes(),
            );
        } finally {
            $staged?->discard();
            fclose($stream);
        }
    }
}
