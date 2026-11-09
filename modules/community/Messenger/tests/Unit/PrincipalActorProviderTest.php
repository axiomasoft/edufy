<?php

declare(strict_types=1);

namespace Messenger\Tests\Unit;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Edufy\Runtime\Auth\PrincipalUser;
use Illuminate\Http\Request;
use Messenger\Infrastructure\Chatom\PrincipalActor;
use Messenger\Infrastructure\Chatom\PrincipalActorProvider;
use PHPUnit\Framework\TestCase;

/** Loads the pinned Chatom actor contracts and checks the adapter against them. */
final class PrincipalActorProviderTest extends TestCase
{
    public function test_adapter_satisfies_the_real_actor_contracts_from_the_account_id(): void
    {
        $provider = new PrincipalActorProvider;
        self::assertInstanceOf(ActorProvider::class, $provider);
        $actors = $provider->resolveMany(['01920000-0000-7000-8000-000000000001']);
        $actor = $actors['01920000-0000-7000-8000-000000000001'];
        self::assertInstanceOf(Actor::class, $actor);
        self::assertInstanceOf(PrincipalActor::class, $actor);
        self::assertTrue($provider->recognizes($actor));
        self::assertSame('01920000-0000-7000-8000-000000000001', $actor->getChatomId());
        self::assertNull($actor->getChatomAvatar());

        $request = Request::create('/chat', 'GET');
        $request->setUserResolver(static fn (): PrincipalUser => new PrincipalUser(
            id: '01920000-0000-7000-8000-000000000002',
            audience: 'community',
            sessionRevision: 1,
            principalRevision: 1,
            expiresAt: '2026-10-10T00:01:00Z',
        ));
        $fromRequest = $provider->fromRequest($request);
        self::assertInstanceOf(Actor::class, $fromRequest);
        self::assertSame('01920000-0000-7000-8000-000000000002', $fromRequest->getChatomId());
    }
}
