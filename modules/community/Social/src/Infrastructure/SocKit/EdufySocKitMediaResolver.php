<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use DateTimeImmutable;
use Edufy\Runtime\Auth\PrincipalUser;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use SocKit\Actors\Enums\ActorKind;
use SocKit\Actors\Enums\ContextProvenance;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Posts\Contracts\MediaResolver;
use SocKit\Posts\Data\MediaReference;

final readonly class EdufySocKitMediaResolver implements MediaResolver
{
    public function __construct(private WireClient $files, private Request $request) {}

    public function associate(OperationHandle $handle, MediaReference $media): AuthorizationDecision
    {
        SocKitWireBoundary::outsideTransaction();
        $school = $handle->surface->host->value;
        $actor = $handle->actor->actor;
        if ($handle->surface->panel->value !== 'edufy.social' || $handle->actor->kind !== ActorKind::Person
            || $handle->actor->provenance !== ContextProvenance::Http || $handle->surface->host->type !== 'school' || ! Str::isUuid($school) || $handle->actor->installation->id !== $school
            || $media->owner !== 'files' || ! Str::isUuid($media->id) || $actor?->type !== 'account' || ! Str::isUuid($actor->id)) {
            return AuthorizationDecision::deny('media.invalid_reference');
        }
        $user = Auth::guard('principal')->user();
        $credential = $this->request->headers->get('X-Actor-Credential');
        if (! $user instanceof PrincipalUser || $user->audience !== 'community' || $user->getAuthIdentifier() !== $actor->id
            || ($user->scope['type'] ?? null) !== 'audience' || ($user->scope['owner'] ?? null) !== 'community'
            || ($user->scope['purpose'] ?? null) !== 'principal' || ($user->scope['id'] ?? null) !== null
            || new DateTimeImmutable($user->expiresAt) <= new DateTimeImmutable || ! is_string($credential) || $credential === '') {
            return AuthorizationDecision::deny('media.missing_actor_credential');
        }

        $reply = $this->files->call('files.references.visibility', ['actor_id' => $actor->id, 'file_ids' => [$media->id]],
            new CallContext(CallContext::uuid(), CallContext::uuid(),
                scope: ['type' => 'school', 'owner' => 'files', 'id' => $school, 'purpose' => 'references.visibility'],
                actorCredential: $credential));
        $rows = $reply->data['result']['grants'] ?? null;
        if (! $reply->ok() || $reply->pending() || ! is_array($rows) || count($rows) !== 1) {
            return AuthorizationDecision::unknown('media.visibility_unavailable');
        }

        return ($rows[0]['file_id'] ?? null) === $media->id && ($rows[0]['visible'] ?? null) === true
            ? AuthorizationDecision::allow('media.visible') : AuthorizationDecision::deny('media.invisible');
    }
}
