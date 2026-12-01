<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Gating;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Ai\Core\Exceptions\OfficeException;

final readonly class RequireTenantVaulterFeatureMiddleware
{
    public function __construct(
        private TenantFeatureEntitlementPort $entitlements,
    ) {}

    public function handle(Request $request, Closure $next, string ...$featureKeys): Response
    {
        $actorRef = $request->user()?->getAuthIdentifier() ?? $request->attributes->get('edufy_actor_ref');
        if ($actorRef === null && $request->hasHeader('X-Actor-Credential')) {
            $actorRef = app(\Files\Application\Permissions\CanonicalActor::class)->accountId($request->header('X-Actor-Credential'));
        }
        try {
            $resolver = app(\Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver::class);
            $tenantId = $resolver->current();
            if ($resolver->toDomainTenantRef() !== 'school:'.$tenantId) {
                return new Response('Active school required', Response::HTTP_FORBIDDEN);
            }
            $actorRef = TariffGatedCollaborationProtocolDriver::normalizeActorRef($actorRef);
        } catch (\InvalidArgumentException|\Tenant\Exceptions\Context\ScopeRequired) {
            return new Response('Active school and authenticated actor required', Response::HTTP_FORBIDDEN);
        }

        if ($tenantId === '' || $actorRef === '' || $featureKeys === []) {
            return new Response('Tenant entitlement required', Response::HTTP_FORBIDDEN);
        }

        $officeRoute = $featureKeys === ['vaulter.ai.documents', 'vaulter.ai.sheets'];
        if ($officeRoute && $request->has('profile')) {
            $profile = $request->input('profile');
            if (!in_array($profile, ['documents', 'sheets'], true)) {
                return new Response('Unknown Office profile', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $featureKeys = ['vaulter.ai.'.$profile];
        }

        try {
            $decisions = $this->entitlements->checkMany(
                tenantId: $tenantId,
                actorRef: $actorRef,
                featureKeys: array_values($featureKeys),
                serviceContexts: ['school_lesson'],
                purpose: 'vaulter.route_entitlement_check',
                throwOnUnavailable: true,
            );
        } catch (OfficeException) {
            return new Response('Entitlement service temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        foreach ($featureKeys as $key) {
            if (($decisions[$key]['allowed'] ?? false) === true) {
                $request->attributes->set('edufy_tenant_uuid', $tenantId);
                $request->attributes->set('edufy_actor_ref', $actorRef);
                if ($officeRoute) {
                    $request->attributes->set('edufy_office_profile', $key === 'vaulter.ai.sheets' ? 'sheets' : 'documents');
                }
                $db = app(\Vaulter\Database\VaulterDatabase::class)->connection();
                $db->statement("SELECT set_config('vaulter.tenant_id', ?, false)", [$tenantId]);
                try {
                    return $next($request);
                } finally {
                    $db->statement('RESET files.permission_drive');
                    $db->statement('RESET vaulter.tenant_id');
                }
            }
        }

        return new Response('Tenant is not entitled to requested Vaulter feature.', Response::HTTP_FORBIDDEN);
    }
}

final readonly class OfficeHttpContext implements \Vaulter\Ai\Core\Contracts\CallContextResolver
{
    public function resolve(Request $request): ?\Vaulter\Ai\Core\Data\CallContext
    {
        $tenant = $request->attributes->get('edufy_tenant_uuid');
        $actor = $request->attributes->get('edufy_actor_ref');
        $profile = $request->attributes->get('edufy_office_profile', 'documents');
        if (!$tenant || !$actor || !in_array($profile, ['documents', 'sheets'], true)) {
            return null;
        }
        $scope = config('vaulter-ai-'.$profile.'.default_project_scope', 'default');
        return new \Vaulter\Ai\Core\Data\CallContext($tenant, $scope, $actor, $profile, actor: self::account($actor),
            attributes: ['school_id' => $tenant, 'actor_credential' => $request->header('X-Actor-Credential')]);
    }
    public static function account(string $principal): \Illuminate\Foundation\Auth\User
    {
        $id = substr(TariffGatedCollaborationProtocolDriver::normalizeActorRef($principal), 5);
        $user = new \Illuminate\Foundation\Auth\User;
        $user->setKeyType('string');
        $user->setIncrementing(false);
        return $user->forceFill(['id' => $id]);
    }
}

/** Signed hub callbacks execute with the same RLS scope as the issuer of the room. */
final class RoomTenantMiddleware
{
    private const SCHOOLS = 'files:collaboration:schools';

    public static function remember(string $tenant, string $node): void
    {
        $redis = \Illuminate\Support\Facades\Redis::connection(config('files.vaulter.room_redis_connection'));
        $redis->sadd(self::SCHOOLS, $tenant);
        $document = app(\Vaulter\Database\VaulterDatabase::class)->transaction(fn ($db) =>
            $db->table('v_documents')->where('tenant_id', $tenant)->where('node_id', $node)->value('id'));
        if ($document === null) {
            throw new \LogicException('Collaboration document is outside its issuing school.');
        }
        $redis->set('files:collaboration:node:'.$node, $tenant);
        $redis->set('files:collaboration:document:'.$document, $tenant);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $attribute = \Vaulter\Collaboration\Http\Middleware\ResolveCollaborationCall::ATTRIBUTE;
        $call = $request->attributes->get($attribute);
        if ($request->routeIs('vaulter.sheets.realtime.owner.*')) {
            $call = app(\Vaulter\Collaboration\RoomTokens::class)->verify($request->bearerToken(), \Vaulter\Sheets\Realtime\WorkbookRoomDriver::VERSION);
        }
        if ($call instanceof \Vaulter\Collaboration\CollaborationCall && \Illuminate\Support\Str::isUuid($call->tenant)) {
            $request->attributes->set($attribute, $call);
            return $this->within($call->tenant, fn () => $next($request));
        }

        // These routes authenticate the whole raw body using VerifyHubSignature before this middleware.
        if (!in_array(\Vaulter\Collaboration\Http\Middleware\VerifyHubSignature::class, $request->route()->middleware(), true)) {
            abort(401);
        }
        \Vaulter\Collaboration\Http\Support\HubProtocol::require($request);
        $request->attributes->set('files_signed_hub', true);
        if ($request->routeIs('*.hub.recheck')) {
            $entries = $request->validate(['connections' => 'required|list|min:1|max:'.\Vaulter\Collaboration\Revocation\SessionChecks::MAX_RECHECK,
                'connections.*.id' => 'required|string|max:191', 'connections.*.token' => 'required|string'])['connections'];
            $answers = [];
            foreach ($entries as $entry) {
                $call = app(\Vaulter\Collaboration\RoomTokens::class)->verify($entry['token'], 'yjs/2');
                if (!$call || !\Illuminate\Support\Str::isUuid($call->tenant)) {
                    $answers[] = ['id' => $entry['id'], 'access' => 'none', 'reason' => 'token', 'jti' => null];
                    continue;
                }
                $request->attributes->set($attribute, $call);
                $answers[] = $this->within($call->tenant, fn () => app(\Vaulter\Collaboration\Revocation\SessionChecks::class)->recheck([$entry])[0]);
            }
            return \Vaulter\Collaboration\Http\Support\HubProtocol::mark(response()->json(['results' => $answers]));
        }

        $redis = \Illuminate\Support\Facades\Redis::connection(config('files.vaulter.room_redis_connection'));
        $node = $request->input('document_id', $request->input('document'));
        if ($node !== null || $request->routeIs('*.commands.settle') || $request->routeIs('*.hub.checkpoint')) {
            $key = match (true) {
                $request->has('document_id') => 'document:'.$node,
                $request->has('document') => 'node:'.$node,
                default => 'command:'.(string) $request->input('id'),
            };
            $tenant = $redis->get('files:collaboration:'.$key);
            abort_unless(is_string($tenant) && \Illuminate\Support\Str::isUuid($tenant), 404);
            $response = $this->within($tenant, fn () => $next($request));
            if ($request->routeIs('*.commands.next') && $response->isSuccessful() && is_string($id = $response->getData()->command->id ?? null)) {
                $redis->set('files:collaboration:command:'.$id, $tenant);
            }
            return $response;
        }
        abort_unless($request->routeIs('*.commands.next', '*.compaction.lease'), 422);
        $compaction = $request->routeIs('*.compaction.lease');
        $limit = $request->input('max', 1);
        $results = [];
        $pending = 0;
        $documents = [];
        foreach ($redis->smembers(self::SCHOOLS) as $school) {
            if ($compaction && is_int($limit) && $limit > 0) {
                $remaining = $limit - count($results);
                if ($remaining <= 0) {
                    if ($request->input('report') !== true) {
                        break;
                    }
                    $outstanding = $this->within($school, fn () => app(\Vaulter\Collaboration\Persistence\CompactionLeases::class)->pending());
                    $pending += $outstanding['total'];
                    foreach ($outstanding['generations'] as $generation) {
                        $documents[] = $generation['document'].':'.$generation['generation'];
                    }
                    continue;
                }
                $request->merge(['max' => $remaining]);
            }
            $response = $this->within($school, fn () => $next($request));
            if (!$response->isSuccessful()) {
                return $response;
            }
            $items = $response->getData(true);
            array_push($results, ...($compaction ? $items : $items['targets']));
            $pending += (int) $response->headers->get('X-Vaulter-Collab-Pending', '0');
            if ($ids = $response->headers->get('X-Vaulter-Collab-Pending-Documents')) {
                $documents[] = $ids;
            }
        }
        $response = response()->json($compaction ? $results : ['targets' => $results]);
        if ($compaction && $request->input('report') === true) {
            $response->headers->set('X-Vaulter-Collab-Pending', (string) $pending);
            $response->headers->set('X-Vaulter-Collab-Pending-Documents', implode(',', $documents));
        }
        return \Vaulter\Collaboration\Http\Support\HubProtocol::mark($response);
    }

    private function within(string $school, Closure $operation): mixed
    {
        return app(\Edufy\Kernel\Tenancy\TenantContext::class)->runFor(new \Edufy\Kernel\Tenancy\TenantKey('school', $school),
            function () use ($school, $operation) {
                $db = app(\Vaulter\Database\VaulterDatabase::class)->connection();
                $db->statement("SELECT set_config('vaulter.tenant_id', ?, false)", [$school]);
                try {
                    return $operation();
                } finally {
                    $db->statement('RESET files.permission_drive');
                    $db->statement('RESET vaulter.tenant_id');
                }
            });
    }
}

/** Files projects its authenticated Wire account into the same local user identity as DocumentVaultHandlers. */
final class RoomPrincipalResolver implements \Vaulter\Collaboration\Contracts\HostUserResolver
{
    public function find(\Vaulter\ValueObjects\Access\ActorRef $principal): ?\Illuminate\Contracts\Auth\Access\Authorizable
    {
        $call = request()->attributes->get(\Vaulter\Collaboration\Http\Middleware\ResolveCollaborationCall::ATTRIBUTE);
        $user = new \Illuminate\Foundation\Auth\User;
        $actor = request()->attributes->get('edufy_actor_ref');
        $verified = $call instanceof \Vaulter\Collaboration\CollaborationCall && $call->principal == $principal;
        if ((!$verified && !request()->attributes->get('files_signed_hub', false) && $actor !== 'user:'.$principal->id)
            || $user->getMorphClass() !== $principal->type || !\Illuminate\Support\Str::isUuid($principal->id)) {
            return null;
        }
        $user->setKeyType('string');
        $user->setIncrementing(false);
        return $user->forceFill(['id' => $principal->id]);
    }
}
