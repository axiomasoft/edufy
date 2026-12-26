<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Tenancy\EdufyScopedContextResolver;
use Files\Infrastructure\FilesDocumentActivity;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Enums\ContextKind;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Content\ContentAvailabilityGuard;
use Vaulter\Drive\Content\ContentDelivery;
use Vaulter\Drive\Content\DownloadGuards;
use Vaulter\Drive\Data\FileStream;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Exceptions\Contracts\ProblemException;
use Vaulter\ValueObjects\Access\Actor;

final readonly class EncryptedDocumentStreamGrantService
{
    private const array INLINE_MIME_TYPES = ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'];

    public function __construct(
        private VaulterDatabase $database,
        private EdufyVaulterTenantResolver $tenant,
        private TenantContextResolver $context,
        private TenantRuntime $runtime,
        private Encrypter $encrypter,
        private OperationGuard $access,
        private DownloadGuards $downloadGuards,
        private ContentAvailabilityGuard $availability,
        private ContentDelivery $delivery,
    ) {}

    /** @return array{delivery_mode: string, stream_url: string, expires_at: string, node_id: string, revision_id: string, blob_ref: string} */
    public function issue(
        DriveContext $ctx,
        Node $node,
        FileRevision $rev,
        string $actorId,
        string $callerService,
        int $ttlSeconds,
        string $purpose,
    ): array {
        if ($ttlSeconds < 1 || $ttlSeconds > 300) {
            throw new InvalidArgumentException('files.grants.ttl_exceeds_300s');
        }
        if ($ctx->actor->isSystem() || (string) $ctx->actor->ref()->id !== $actorId || ! Str::isUuid($actorId)) {
            throw new AccessDeniedHttpException;
        }
        if ($callerService === '' || strlen($callerService) > 64 || $purpose === '' || strlen($purpose) > 64) {
            throw new InvalidArgumentException('Invalid stream grant caller or purpose.');
        }

        $claims = 'files.document-stream:'.$this->tenant->toDomainTenantRef().':'.bin2hex(random_bytes(32));
        $token = rtrim(strtr($this->encrypter->encrypt($claims, false), '+/', '-_'), '=');

        return $this->database->transaction(function () use ($ctx, $node, $rev, $actorId, $callerService, $ttlSeconds, $purpose, $token): array {
            $tenant = $this->tenant->current();
            $driveId = (string) $ctx->driveId();
            [$drive, $node, $rev] = $this->lockTarget($tenant, $driveId, $node->getRawOriginal('id'), $rev->getRawOriginal('id'));
            $context = DriveContext::for($drive, $ctx->actor, $ctx->correlationId);
            $this->access->authorize($context, Ability::Download, $node, OperationKind::ContentEgress);
            $this->downloadGuards->check($context, $node, $rev);
            [, , , $blob] = $this->availability->selection($node, $rev);
            $mime = $this->mimeType($rev);
            $db = $this->database->connection();
            $now = new DateTimeImmutable($db->scalar('SELECT clock_timestamp()'), new DateTimeZone('UTC'));
            $expires = $now->setTimezone(new DateTimeZone('UTC'))->modify("+{$ttlSeconds} seconds");
            $db->table('att_document_stream_grants')->insert([
                'id' => (string) Str::uuid7(),
                'token_hash' => hash('sha256', $token),
                'tenant_id' => $tenant,
                'drive_id' => $driveId,
                'node_id' => $node->id,
                'revision_id' => $rev->id,
                'blob_ref' => $blob->id,
                'actor_id' => $actorId,
                'caller_service' => $callerService,
                'purpose' => $purpose,
                'mime_type' => $mime,
                'disposition' => $this->disposition($mime),
                'expires_at' => $expires->format('Y-m-d\TH:i:s.uP'),
                'created_at' => $now->format('Y-m-d\TH:i:s.uP'),
            ]);

            return [
                'delivery_mode' => 'stream_grant',
                'stream_url' => route('files.documents.stream', ['grantToken' => $token], absolute: false),
                'expires_at' => $expires->format('Y-m-d\TH:i:s.uP'),
                'node_id' => (string) $node->id,
                'revision_id' => (string) $rev->id,
                'blob_ref' => (string) $blob->id,
            ];
        });
    }

    /** @return array{stream: FileStream, mime_type: string, disposition: string} */
    public function open(string $token, string $actorId, string $callerService): array
    {
        try {
            return $this->withGrantTenant($token, fn () => $this->database->transaction(
                function () use ($token, $actorId, $callerService): array {
                    $db = $this->database->connection();
                    $nowDb = $db->selectOne('SELECT clock_timestamp() AS ts')->ts;
                    $grants = $this->grants($token, $actorId, $callerService)->where('expires_at', '>', $nowDb);
                    $grant = (clone $grants)->first() ?? throw new AccessDeniedHttpException;

                    [$drive, $node, $revision] = $this->lockTarget($grant->tenant_id, $grant->drive_id, $grant->node_id, $grant->revision_id);
                    if ($grants->sharedLock()->first() === null || (string) $revision->blob_id !== $grant->blob_ref
                        || $this->mimeType($revision) !== $grant->mime_type || $this->disposition($grant->mime_type) !== $grant->disposition) {
                        throw new AccessDeniedHttpException;
                    }

                    // The controller resolves the current canonical account before redeeming the grant.
                    $user = new User;
                    $user->setKeyType('string');
                    $user->setIncrementing(false);
                    $user->forceFill(['id' => $actorId]);
                    $context = DriveContext::for($drive, Actor::user($user), (string) Str::ulid());
                    $stream = $this->delivery->stream($context, $node, $revision);
                    try {
                        $db->table('v_activity')->insert([
                            'id' => (string) Str::uuid7(),
                            'tenant_id' => $grant->tenant_id,
                            'drive_id' => $grant->drive_id,
                            'actor_id' => $actorId,
                            'actor_type' => 'user',
                            'verb' => FilesDocumentActivity::Downloaded->value,
                            'event_id' => $context->correlationId,
                            'target_type' => Node::MORPH_ALIAS,
                            'target_id' => $grant->node_id,
                            'context' => json_encode([
                                'grant_id' => $grant->id,
                                'revision_id' => $grant->revision_id,
                                'caller_service' => $callerService,
                                'purpose' => $grant->purpose,
                            ], JSON_THROW_ON_ERROR),
                            'created_at' => $db->raw('clock_timestamp()'),
                        ]);
                    } catch (\Throwable $error) {
                        fclose($stream->stream);
                        throw $error;
                    }

                    return ['stream' => $stream, 'mime_type' => $grant->mime_type, 'disposition' => $grant->disposition];
                },
                attempts: 1,
            ));
        } catch (ProblemException $error) {
            throw new AccessDeniedHttpException(previous: $error);
        }
    }

    public function revoke(string $token, string $actorId, string $callerService): bool
    {
        return $this->withGrantTenant($token, fn () => $this->database->transaction(
            fn () => $this->grants($token, $actorId, $callerService)
                ->update(['revoked_at' => $this->database->connection()->raw('clock_timestamp()')]) === 1,
        ));
    }

    private function grants(string $token, string $actorId, string $callerService): Builder
    {
        return $this->database->connection()->table('att_document_stream_grants')->where([
            'tenant_id' => $this->tenant->current(),
            'token_hash' => hash('sha256', $token),
            'actor_id' => $actorId,
            'caller_service' => $callerService,
        ])->whereNull('revoked_at');
    }

    /** @return array{Drive, Node, FileRevision} */
    private function lockTarget(string $tenant, string $driveId, ?string $nodeId, ?string $revisionId): array
    {
        if ($nodeId === null || $revisionId === null) {
            throw new AccessDeniedHttpException;
        }
        $this->database->lockAggregateShared('drives', $driveId);
        $drive = Drive::query()->whereKey($driveId)->where('tenant_id', $tenant)->where('status', '<>', 'deleting')->first();
        $node = Node::query()->whereKey($nodeId)->where(['drive_id' => $driveId, 'tenant_id' => $tenant])
            ->whereNull('trashed_at')->lockForUpdate()->first();
        $file = $node?->file()->where('tenant_id', $tenant)->lockForUpdate()->first();
        $revision = $file?->versions()->whereKey($revisionId)->where('tenant_id', $tenant)->lockForUpdate()->first();
        if ($drive === null || $node === null || $revision === null || $revision->scan_status !== 'clean') {
            throw new AccessDeniedHttpException;
        }

        return [$drive, $node, $revision];
    }

    private function withGrantTenant(string $token, \Closure $operation): mixed
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,1024}\z/', $token) !== 1) {
            throw new AccessDeniedHttpException;
        }
        try {
            $claims = $this->encrypter->decrypt(strtr($token, '-_', '+/'), false);
        } catch (DecryptException $error) {
            throw new AccessDeniedHttpException(previous: $error);
        }
        if (preg_match('/\Afiles\.document-stream:([a-z]+):(installation|[a-f0-9-]{36}):[a-f0-9]{64}\z/', $claims, $parts) !== 1) {
            throw new AccessDeniedHttpException;
        }
        $key = new TenantKey($parts[1], $parts[1] === 'platform' ? null : $parts[2]);
        $active = $this->context->currentOrNull();
        $runtime = $this->runtime->current();
        $identity = $runtime->context?->identity;
        if (($active !== null && EdufyScopedContextResolver::toDomainTenantRef($active) !== $parts[1].':'.$parts[2])
            || ($identity !== null && ($identity->namespace !== $key->type || strtolower($identity->id) !== $key->id))) {
            throw new AccessDeniedHttpException;
        }

        if ($key->isPlatform() && $runtime->kind !== ContextKind::Central) {
            return $this->runtime->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('files:document_stream'), $operation);
        }

        return $this->context->runFor($key, $operation);
    }

    private function mimeType(FileRevision $revision): string
    {
        $mime = strtolower((string) $revision->mime_type);

        return strlen($mime) <= 128 && preg_match('~\A[a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+\z~', $mime) === 1
            ? $mime : 'application/octet-stream';
    }

    private function disposition(string $mime): string
    {
        return in_array($mime, self::INLINE_MIME_TYPES, true) ? 'inline' : 'attachment';
    }
}
