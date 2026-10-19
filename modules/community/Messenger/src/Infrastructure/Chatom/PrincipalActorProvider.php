<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Edufy\Runtime\Auth\PrincipalUser;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Http\Request;

/** Resolves Chatom actors from the principal account id only. */
final class PrincipalActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'account';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        $actors = [];
        foreach ($ids as $id) {
            $actors[$id] = new PrincipalActor((string) $id);
        }

        return $actors;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof PrincipalActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $user = $request->user();
        if (! $user instanceof PrincipalUser && is_string($request->headers->get('X-Actor-Credential')) && $request->headers->get('X-Actor-Credential') !== '') {
            try {
                $user = $request->user('principal');
            } catch (CapabilityUnavailable $e) {
                throw $e;
            }
        }
        if (! $user instanceof PrincipalUser) {
            return null;
        }

        return new PrincipalActor((string) $user->getAuthIdentifier());
    }
}
