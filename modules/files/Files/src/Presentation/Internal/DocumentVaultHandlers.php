<?php

declare(strict_types=1);

namespace Files\Presentation\Internal;

use Closure;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Vault\ApplyDocumentLegalHold;
use Files\Application\Vault\EnsureCrmVaultFolder;
use Files\Application\Vault\InitDocumentUpload;
use Files\Application\Vault\IssueDocumentReadGrant;
use Files\Application\Vault\ListDriveNodes;
use Files\Application\Vault\PrepareImmutableDocumentUpload;
use Files\Application\Vault\StoreImmutableDocument;
use Files\Application\Vault\VerifyDocumentIntegrity;
use Files\Infrastructure\Clients\WireCaller;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Files\Infrastructure\Vaulter\EncryptedDocumentStreamGrantService;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tenant\Contracts\Runtime\TenantRuntime;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Exceptions\Uploads\OffsetMismatchException;
use Vaulter\Exceptions\Contracts\ProblemException;
use Vaulter\ValueObjects\Access\Actor;
use WeakMap;

final class DocumentVaultHandlers
{
    private const array DOCUMENT_UPLOAD_CALLERS = ['commerce', 'admin', 'school'];

    private const array CALLERS = [
        'files.documents.uploads.init' => self::DOCUMENT_UPLOAD_CALLERS,
        'files.documents.store_immutable' => self::DOCUMENT_UPLOAD_CALLERS,
        'files.documents.issue_read_grant' => ['commerce', 'school', 'admin', 'student'],
        'files.commerce_assets.issue_read_grant' => ['commerce'],
        'files.documents.apply_legal_hold' => ['commerce', 'school', 'admin'],
        'files.documents.verify_integrity' => ['commerce', 'school', 'admin'],
        'files.drive.nodes.list' => ['admin', 'school'],
        'files.crm_vault.ensure_folder' => ['school', 'public', 'commerce', 'admin'],
    ];

    /** @var WeakMap<OperationRequest, Actor> */
    private readonly WeakMap $authorized;

    /** @var WeakMap<OperationRequest, true> */
    private readonly WeakMap $platformAdministrators;

    public function __construct(
        private readonly CanonicalActor $actors,
        private readonly TenantContextResolver $tenants,
        private readonly TenantRuntime $runtime,
        private readonly VaulterDatabase $database,
        private readonly CredentialStore $credentials,
    ) {
        $this->authorized = new WeakMap;
        $this->platformAdministrators = new WeakMap;
    }

    public function bind(HandlerRegistry $handlers): void
    {
        $store = new StoreImmutableHandler($this, app(IdempotencyRegistry::class));
        $handlers->bind('files.documents.store_immutable', $store->execute(...), $this->authorize(...), $store->prepareCommand(...));
        $handlers->bind('files.documents.uploads.init', fn (OperationRequest $request) => $this->command($request,
            fn (Actor $actor, string $env) => app(InitDocumentUpload::class)->execute(
                $request->payload, $env, $actor, $request->caller->service, $request->correlationId)), $this->authorize(...));
        $handlers->bind('files.documents.apply_legal_hold', fn (OperationRequest $request) => $this->command($request,
            fn (Actor $actor, string $env) => app(ApplyDocumentLegalHold::class)->execute(
                $request->payload, $env, $actor, $request->operationId, $request->correlationId,
                isset($this->platformAdministrators[$request]))), $this->authorize(...), $this->prepareLegalHold(...));
        $handlers->bind('files.crm_vault.ensure_folder', fn (OperationRequest $request) => $this->command($request,
            fn (Actor $actor, string $env) => app(EnsureCrmVaultFolder::class)->execute(
                $request->payload, $env, $actor, $request->correlationId)), $this->authorize(...));
        $handlers->bind('files.documents.issue_read_grant', fn (OperationRequest $request) => $this->command($request,
            fn (Actor $actor, string $env) => app(IssueDocumentReadGrant::class)->execute(
                $request->payload, $env, $actor, $request->caller->service, $request->correlationId)), $this->authorize(...));
        $handlers->bind('files.documents.verify_integrity', fn (OperationRequest $request) => $this->query($request,
            fn (Actor $actor, string $env) => app(VerifyDocumentIntegrity::class)->execute(
                $request->payload, $env, $actor, $request->correlationId)));
        $handlers->bind('files.drive.nodes.list', fn (OperationRequest $request) => $this->query($request,
            fn (Actor $actor, string $env) => app(ListDriveNodes::class)->execute(
                $request->payload, $env, $actor, $request->correlationId)));
    }

    private function authorize(OperationRequest $request): string
    {
        if (!in_array($request->caller->service, self::CALLERS[$request->operation->id], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if (in_array($request->operation->id, ['files.documents.uploads.init', 'files.documents.store_immutable'], true)
            && $request->caller->service === 'school'
            && $request->payload['drive_profile'] === 'billing-legal-docs') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $tenant = $this->tenant($request->scope['type'], $request->scope['id']);
        $env = $this->environment($request);
        $this->assertTenant($tenant);
        if ($request->operation->id === 'files.crm_vault.ensure_folder'
            && in_array($request->caller->service, ['public', 'school'], true)) {
            $caller = $request->caller->service;
            [$path, $kind] = $caller === 'public' ? ['leads', 'enrollment_request'] : ['processes', 'process_instance'];
            $properties = $request->payload['properties'];
            $entityId = $properties['crm_entity_id'] ?? '';
            if ($tenant->type === 'school' && $request->payload['owner_ref'] === 'school_crm:'.$tenant->id
                && ($properties['school_id'] ?? null) === $tenant->id && Str::isUuid($entityId)
                && ($properties['crm_entity_type'] ?? null) === $kind
                && $request->payload['folder_path'] === '/'.$path.'/'.$entityId) {
                // The folder operation can be replayed by the same service after the interactive session is gone.
                $this->authorized[$request] = $request->actorCredential === null
                    ? Actor::system('CRM folder provisioning by '.$caller)
                    : $this->actor($request->actorCredential);

                return 'service:'.$caller.':'.$tenant->type.':'.$tenant->id.':'.$env;
            }
            if ($request->actorCredential === null) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }
        $actor = $this->actor($request->actorCredential);
        $this->authorized[$request] = $actor;

        return 'actor:'.$actor->ref()->id.':'.$tenant->type.':'.$tenant->id.':'.$env;
    }

    private function prepareLegalHold(OperationRequest $request): void
    {
        if ($request->caller->service !== 'admin' || !isset($request->payload['requested_until'])) {
            return;
        }
        $identity = app(WireCaller::class)->client('identity');
        $actor = $this->authorized[$request];
        $grant = $identity?->call('identity.global_grants.evaluate', [
            'actor_id' => $actor->ref()->id, 'permission' => 'platform.administer',
        ], new CallContext(
            CallContext::uuid(), $request->correlationId,
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'global_grants.evaluate'],
        ));
        $decision = $grant?->data['result'] ?? [];
        if ($grant?->ok() && ($decision['allowed'] ?? false) === true && ($decision['basis'] ?? null) === 'platform_admin') {
            $this->platformAdministrators[$request] = true;
        }
    }

    public function command(OperationRequest $request, Closure $operation): HandlerResult
    {
        // The nested transaction is a savepoint. A terminal error can be remembered by Wire after SQL effects roll back.
        return new HandlerResult(['result' => $this->scoped($request,
            fn (Actor $actor, string $env) => $this->database->transaction(function () use ($actor, $env, $operation): array {
                // Wire already owns the outer SQL transaction. Vaulter installs RLS automatically only for its own outer transaction.
                $db = $this->database->connection();
                $previous = $db->scalar("SELECT current_setting('vaulter.tenant_id', true)") ?? '';
                $db->select("SELECT set_config('vaulter.tenant_id', ?, true)", [app(EdufyVaulterTenantResolver::class)->current()]);
                $result = $operation($actor, $env);
                $db->statement('SET CONSTRAINTS ALL IMMEDIATE');
                $db->select("SELECT set_config('vaulter.tenant_id', ?, true)", [$previous]);

                return $result;
            }, attempts: 1))]);
    }

    private function query(OperationRequest $request, Closure $operation): HandlerResult
    {
        $this->authorize($request);

        return new HandlerResult(['result' => $this->scoped($request, $operation)]);
    }

    public function scoped(OperationRequest $request, Closure $operation): mixed
    {
        $actor = $this->authorized[$request] ?? throw new WireException(ErrorCode::Forbidden);
        $tenant = $this->tenant($request->scope['type'], $request->scope['id']);

        return $this->translate(fn () => $this->tenants->runFor($tenant, fn () => $operation($actor, $this->environment($request))));
    }

    public function chunk(Request $request, string $stagedUploadId): JsonResponse
    {
        return $this->transfer($request, $stagedUploadId, true);
    }

    public function complete(Request $request, string $stagedUploadId): JsonResponse
    {
        return $this->transfer($request, $stagedUploadId, false);
    }

    private function transfer(Request $request, string $id, bool $chunk): JsonResponse
    {
        try {
            return $this->translate(function () use ($request, $id, $chunk): JsonResponse {
                $caller = $this->credentials->authenticate($request->header('Authorization'))
                    ?? throw new WireException(ErrorCode::Unauthenticated);
                if (!$caller->may('files.documents.uploads.init') || !in_array($caller->service, self::CALLERS['files.documents.uploads.init'], true)) {
                    throw new WireException(ErrorCode::Forbidden);
                }
                $actor = $this->actor($request->header('X-Actor-Credential'));
                [$type, $tenantId] = explode(':', (string) $request->query('tenant', ''), 2) + [1 => null];
                $tenant = $this->tenant($type, $tenantId);
                $this->assertTenant($tenant);
                $env = $request->query('environment');
                if (!in_array($env, ['test', 'live'], true)) {
                    throw new WireException(ErrorCode::Invalid);
                }
                $offset = $request->header('Upload-Offset');
                if ($chunk && (!is_string($offset) || preg_match('/\A[0-9]{1,9}\z/', $offset) !== 1)) {
                    throw new WireException(ErrorCode::Invalid, [['reason' => 'files.invalid_upload_offset']]);
                }
                $bytes = $chunk ? $request->getContent(asResource: true) : null;
                try {
                    $result = $this->tenants->runFor($tenant, fn () => app(InitDocumentUpload::class)->transfer(
                        $id, $env, $actor, $caller->service, $bytes, $chunk ? (int) $offset : null));
                } finally {
                    if (is_resource($bytes)) {
                        fclose($bytes);
                    }
                }

                return new JsonResponse($result, 200, $chunk ? ['Upload-Offset' => $result['offset']] : []);
            });
        } catch (OffsetMismatchException $error) {
            return new JsonResponse(['code' => 'conflict'], 409, $error->problemHeaders());
        } catch (WireException $error) {
            return new JsonResponse(['code' => $error->error->value, 'details' => $error->details], $error->error->http());
        }
    }

    public function stream(Request $request, string $grantToken): Response
    {
        return $this->download($request, $grantToken, 'files.documents.issue_read_grant');
    }

    public function commerceStream(Request $request, string $grantToken): Response
    {
        return $this->download($request, $grantToken, 'files.commerce_assets.issue_read_grant');
    }

    private function download(Request $request, string $token, string $operation): Response
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        $caller = $this->credentials->authenticate($request->header('Authorization'));
        if ($caller === null) {
            return new Response('', 401, $headers);
        }
        if (!$caller->may($operation) || !in_array($caller->service, self::CALLERS[$operation], true)) {
            return new Response('', 403, $headers);
        }

        try {
            $actor = $this->actor($request->header('X-Actor-Credential'));
            $download = app(EncryptedDocumentStreamGrantService::class)->open($token, $actor->ref()->id, $caller->service);
        } catch (WireException|HttpExceptionInterface|ProblemException) {
            return new Response('', 403, $headers);
        }

        $file = $download['stream'];
        $name = preg_replace('/[\x00-\x1f\x7f]/', '', str_replace(['/', '\\'], '_', $file->filename)) ?: 'document';
        $disposition = $request->query('disposition') === 'attachment' ? 'attachment' : $download['disposition'];

        return new StreamedResponse(static function () use ($file): void {
            try {
                fpassthru($file->stream);
            } finally {
                fclose($file->stream);
            }
        }, 200, $headers + [
            'Content-Type' => $download['mime_type'],
            'Content-Length' => (string) $file->size,
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $name, 'document'),
            'Referrer-Policy' => 'no-referrer',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function environment(OperationRequest $request): string
    {
        $purpose = substr($request->operation->id, strlen('files.'));
        $scope = $request->scope;
        if ($scope['owner'] !== 'files' || !in_array($scope['purpose'], [$purpose, $purpose.'.live', $purpose.'.test'], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $env = str_ends_with($scope['purpose'], '.test') ? 'test' : 'live';

        if ($request->operation->id === 'files.documents.store_immutable') {
            $properties = $request->payload['properties'];
            $prefix = explode('/', $request->payload['folder_path'])[1] ?? null;
            if (($properties['environment'] ?? $env) !== $env
                || (in_array($prefix, ['test', 'live'], true) && $prefix !== $env)) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }

        return $env;
    }

    private function tenant(string $type, ?string $id): TenantKey
    {
        if (!in_array($type, ['school', 'ministry'], true) || $id === null || !Str::isUuid($id)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return new TenantKey($type, $id);
    }

    private function assertTenant(TenantKey $tenant): void
    {
        $current = $this->tenants->currentOrNull();
        $identity = $this->runtime->current()->context?->identity;
        if (($current !== null && ($current->type !== $tenant->type || $current->id !== $tenant->id))
            || ($identity !== null && ($identity->namespace !== $tenant->type || strtolower($identity->id) !== $tenant->id))) {
            throw new WireException(ErrorCode::Forbidden);
        }
    }

    private function actor(?string $credential): Actor
    {
        $id = $this->actors->accountId($credential);
        if ($id === null || !Str::isUuid($id)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $user = new User;
        $user->setKeyType('string');
        $user->setIncrementing(false);
        $user->forceFill(['id' => strtolower($id)]);

        return Actor::user($user);
    }

    private function translate(Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (OffsetMismatchException $error) {
            throw $error;
        } catch (ProblemException $error) {
            throw new WireException(ErrorCode::forHttpStatus($error->httpStatus()), [['reason' => $error->problemCode()]]);
        } catch (HttpExceptionInterface $error) {
            throw new WireException(ErrorCode::forHttpStatus($error->getStatusCode()));
        } catch (ValidationException|\InvalidArgumentException $error) {
            throw new WireException(ErrorCode::Invalid);
        }
    }
}

final class StoreImmutableHandler
{
    /** @var WeakMap<OperationRequest, array> */
    private readonly WeakMap $prepared;

    public function __construct(private readonly DocumentVaultHandlers $handlers, private readonly IdempotencyRegistry $idempotencyRegistry)
    {
        $this->prepared = new WeakMap;
    }

    public function prepareCommand(OperationRequest $request, string $hash, string $binding): void
    {
        if ($this->stored($request, $hash, $binding)) {
            return;
        }

        try {
            $this->prepared[$request] = $this->handlers->scoped($request, function (Actor $actor, string $env) use ($request): array {
                $payload = $request->payload;
                $owner = app(EnsureCrmVaultFolder::class)->owner($payload['drive_profile'], $payload['properties']['owner_ref'] ?? null);

                return app(PrepareImmutableDocumentUpload::class)->execute($payload, $owner, $env, $actor, $request->caller->service,
                    $request->operationId, $request->correlationId) + ['owner' => $owner];
            });
        } catch (WireException $error) {
            // Another process may have committed and cleaned the staging source since the first lookup.
            if (!$this->stored($request, $hash, $binding)) {
                throw $error;
            }
        }
    }

    public function execute(OperationRequest $request): HandlerResult
    {
        $prepared = $this->prepared[$request] ?? throw new WireException(ErrorCode::Unavailable);

        return $this->handlers->command($request, fn (Actor $actor, string $env) => app(StoreImmutableDocument::class)->execute(
            $request->payload, $prepared, $prepared['owner'], $env, $actor, $request->caller->service, $request->operationId,
            $request->correlationId, hash('sha256', $request->fingerprint->forStorage())));
    }

    private function stored(OperationRequest $request, string $hash, string $binding): bool
    {
        $stored = $this->idempotencyRegistry->find($request->caller->service, $request->operationId);
        if ($stored === null) {
            return false;
        }
        if ($stored->authorizationBinding === null || !hash_equals($stored->authorizationBinding, $binding)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if (!hash_equals($stored->inputHash, $hash)) {
            throw new WireException(ErrorCode::IdempotencyConflict);
        }

        return true;
    }
}
