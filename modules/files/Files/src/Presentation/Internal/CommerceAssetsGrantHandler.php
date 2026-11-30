<?php

declare(strict_types=1);

namespace Files\Presentation\Internal;

use Closure;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Vault\EnsureCrmVaultFolder;
use Files\Application\Vault\IssueCommerceAssetReadGrant;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Models\Node;
use Vaulter\Exceptions\Contracts\ProblemException;
use Vaulter\ValueObjects\Access\Actor;

final readonly class CommerceAssetsGrantHandler
{
    public const string OPERATION = 'files.commerce_assets.issue_read_grant';

    public function __construct(
        private CanonicalActor $actors,
        private TenantContextResolver $tenants,
        private TenantRuntime $runtime,
        private EdufyVaulterTenantResolver $vaulterTenant,
        private VaulterDatabase $database,
        private EnsureCrmVaultFolder $vault,
        private IssueCommerceAssetReadGrant $grants,
    ) {}

    public function __invoke(Request $request, ContractCatalog $catalog, CredentialStore $credentials, IdempotencyRegistry $registry): JsonResponse
    {
        $handlers = new HandlerRegistry($catalog, 'files');
        $handlers->bind(self::OPERATION, $this->issue(...));
        $kernel = new WireKernel($catalog, 'files', $credentials, $handlers, $registry);

        return (new FilesWireController($kernel))($request);
    }

    private function authorize(OperationRequest $request): Actor
    {
        if ($request->caller->service !== 'commerce') {
            throw new WireException(ErrorCode::Forbidden, [['reason' => 'files.commerce_assets.caller_not_commerce']]);
        }

        $scope = $request->scope;
        $purpose = $scope['purpose'];
        if ($scope['owner'] !== 'files' || ! in_array($purpose, [
            'commerce_assets.issue_read_grant', 'commerce_assets.issue_read_grant.live', 'commerce_assets.issue_read_grant.test',
        ], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $type = $scope['type'];
        $id = $scope['id'];
        if (! ($type === 'platform' && $id === null)
            && (! in_array($type, ['school', 'ministry'], true) || $id === null || ! Str::isUuid($id))) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $active = $this->tenants->currentOrNull();
        $identity = $this->runtime->current()->context?->identity;
        if (($active !== null && ($active->type !== $type || $active->id !== $id))
            || ($identity !== null && ($identity->namespace !== $type || $identity->id !== $id))) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $account = $this->actors->accountId($request->actorCredential);
        if ($account === null || ! Str::isUuid($account)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $account = strtolower($account);
        if (isset($request->payload['actor_id']) && strtolower($request->payload['actor_id']) !== $account) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $user = new User;
        $user->setKeyType('string');
        $user->setIncrementing(false);
        $user->forceFill(['id' => $account]);

        return Actor::user($user);
    }

    public function issue(OperationRequest $request): HandlerResult
    {
        $actor = $this->authorize($request);

        return $this->withinScope($request, function () use ($request, $actor): HandlerResult {
            $payload = $this->target($request, (string) $actor->ref()->id);
            $result = $this->grants->execute($payload, $this->environment($request), $actor, 'commerce', $request->correlationId);

            return new HandlerResult(['result' => $result]);
        });
    }

    private function target(OperationRequest $request, string $account): array
    {
        $payload = $request->payload;
        $nodeId = strtolower($payload['asset_node_id'] ?? $payload['node_id']);
        $node = Node::query()->whereKey($nodeId)->whereNull('trashed_at')->first()
            ?? throw new WireException(ErrorCode::Forbidden);
        $drive = $this->vault->find((string) $node->drive_id, $this->environment($request));
        $this->database->lockAggregate('drives', $drive->id);
        $node = Node::query()->whereKey($nodeId)->whereNull('trashed_at')->lockForUpdate()->first()
            ?? throw new WireException(ErrorCode::Forbidden);
        if ($drive->profile !== 'school-materials') {
            throw new WireException(ErrorCode::Forbidden);
        }

        if (isset($payload['asset_node_id'])) {
            $files = $node->properties['files'] ?? [];
            if (($files['store_id'] ?? null) !== strtolower($payload['store_id'])
                || ($files['channel_id'] ?? null) !== strtolower($payload['channel_id'])) {
                throw new WireException(ErrorCode::Forbidden, [['reason' => 'files.commerce_assets.storefront_mismatch']]);
            }
        }

        $file = $node->file()->first();
        $revision = isset($payload['revision_id'])
            ? $file?->versions()->whereKey(strtolower($payload['revision_id']))->first()
            : $file?->currentRevision()->first();
        if ($revision === null || $revision->scan_status !== 'clean' || $revision->status !== 'committed') {
            throw new WireException(ErrorCode::Forbidden, [['reason' => 'files.commerce_assets.revision_unavailable']]);
        }
        $blob = 'vaulter:'.$revision->blob_id;
        if (isset($payload['blob_ref']) && $payload['blob_ref'] !== $blob) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return [
            'node_id' => $nodeId,
            'revision_id' => (string) $revision->id,
            'blob_ref' => $blob,
            'actor_id' => $account,
            'order_id' => $payload['order_id'] ?? $payload['store_id'].'/'.$payload['channel_id'],
            'purpose' => 'commerce_asset_download',
            'ttl_seconds' => min(120, $payload['ttl_seconds']),
            'disposition' => $payload['disposition'] ?? null,
        ];
    }

    private function withinScope(OperationRequest $request, Closure $operation): mixed
    {
        $tenant = new TenantKey($request->scope['type'], $request->scope['id']);
        $scoped = fn () => $this->tenants->runFor($tenant, fn () => $this->database->transaction(function () use ($operation) {
            $db = $this->database->connection();
            $previous = $db->scalar("SELECT current_setting('vaulter.tenant_id', true)") ?? '';
            $db->select("SELECT set_config('vaulter.tenant_id', ?, true)", [$this->vaulterTenant->current()]);
            $result = $operation();
            $db->select("SELECT set_config('vaulter.tenant_id', ?, true)", [$previous]);

            return $result;
        }, attempts: 1));

        try {
            return $tenant->isPlatform() && $this->runtime->current()->kind !== 'central'
                ? $this->runtime->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('files:commerce-assets'), $scoped)
                : $scoped();
        } catch (ProblemException $error) {
            throw new WireException(ErrorCode::forHttpStatus($error->httpStatus()), [['reason' => $error->problemCode()]]);
        } catch (HttpExceptionInterface $error) {
            throw new WireException(ErrorCode::forHttpStatus($error->getStatusCode()));
        }
    }

    private function environment(OperationRequest $request): string
    {
        return str_ends_with($request->scope['purpose'], '.test') ? 'test' : 'live';
    }
}
